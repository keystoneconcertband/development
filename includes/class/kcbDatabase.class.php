<?php
declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/kcbLogger.class.php';

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Result;

/**
 * KcbDatabase
 *
 * Modern, Doctrine DBAL-backed database access layer for the Keystone Concert Band
 * application. Provides lazy, shared MySQL/PDO connections with TLS/SSL support,
 * UTF-8 (utf8mb4) encoding, typed parameter binding, safe transaction helpers,
 * schema introspection, and structured exception logging without terminating PHP.
 */
class KcbDatabase
{
    private static ?self $instance = null;

    private Connection $connection;
    private KcbLogger $logger;

    /**
     * @param Connection|null $connection Optional pre-configured DBAL connection (for DI/testing)
     * @param KcbLogger|null  $logger     Optional logger instance
     */
    public function __construct(?Connection $connection = null, ?KcbLogger $logger = null)
    {
        $this->logger = $logger ?? KcbLogger::getInstance();
        $this->connection = $connection ?? DriverManager::getConnection(self::resolveConfig());
    }

    /**
     * Returns the shared per-request database instance.
     */
    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * Closes and clears the shared instance (primarily for testing).
     */
    public static function resetInstance(): void
    {
        if (self::$instance !== null) {
            self::$instance->close();
            self::$instance = null;
        }
    }

    /**
     * Resolves Doctrine DBAL connection parameters from environment variables and settings.ini.php.
     *
     * @param string|null $settingsFile Optional path to an INI file (defaults to includes/class/settings.ini.php)
     * @return array<string, mixed>
     */
    public static function resolveConfig(?string $settingsFile = null): array
    {
        $iniPath = $settingsFile ?? (__DIR__ . '/settings.ini.php');
        $settings = file_exists($iniPath) ? (@parse_ini_file($iniPath) ?: []) : [];

        $host = self::resolveStringOption(['MYSQL_HOST', 'DB_HOST'], $settings['host'] ?? null, 'localhost');
        $dbname = self::resolveStringOption(['MYSQL_DATABASE', 'DB_NAME'], $settings['dbname'] ?? null, '');
        $user = self::resolveStringOption(['MYSQL_USER', 'DB_USER'], $settings['user'] ?? null, '');
        $password = self::resolvePasswordOption(['MYSQL_PASSWORD', 'DB_PASSWORD'], $settings['password'] ?? null);
        $portRaw = self::resolveStringOption(['MYSQL_PORT', 'DB_PORT'], $settings['port'] ?? null, '');

        $driverOptions = [
            PDO::ATTR_TIMEOUT => 3,
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];

        $sslCa = self::resolveStringOption(['MYSQL_SSL_CA', 'DB_SSL_CA'], $settings['ssl_ca'] ?? null, '');
        $sslCert = self::resolveStringOption(['MYSQL_SSL_CERT', 'DB_SSL_CERT'], $settings['ssl_cert'] ?? null, '');
        $sslKey = self::resolveStringOption(['MYSQL_SSL_KEY', 'DB_SSL_KEY'], $settings['ssl_key'] ?? null, '');
        $sslCipher = self::resolveStringOption(['MYSQL_SSL_CIPHER', 'DB_SSL_CIPHER'], $settings['ssl_cipher'] ?? null, '');

        $sslEnv = self::resolveStringOption(['MYSQL_SSL', 'DB_SSL'], $settings['ssl'] ?? null, '');
        $sslEnabled = filter_var($sslEnv, FILTER_VALIDATE_BOOLEAN) || $sslCa !== '' || $sslCert !== '';

        if ($sslEnabled) {
            $attrSslCa = defined('Pdo\Mysql::ATTR_SSL_CA') ? \Pdo\Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA;
            $attrSslVerify = defined('Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT')
                ? \Pdo\Mysql::ATTR_SSL_VERIFY_SERVER_CERT
                : PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT;
            $attrSslKey = defined('Pdo\Mysql::ATTR_SSL_KEY') ? \Pdo\Mysql::ATTR_SSL_KEY : PDO::MYSQL_ATTR_SSL_KEY;
            $attrSslCert = defined('Pdo\Mysql::ATTR_SSL_CERT') ? \Pdo\Mysql::ATTR_SSL_CERT : PDO::MYSQL_ATTR_SSL_CERT;
            $attrSslCipher = defined('Pdo\Mysql::ATTR_SSL_CIPHER') ? \Pdo\Mysql::ATTR_SSL_CIPHER : PDO::MYSQL_ATTR_SSL_CIPHER;

            if ($sslCa !== '') {
                $sslCa = self::resolveSslCaPath($sslCa);
            } else {
                $sslCa = self::discoverSystemCaBundle();
            }

            if ($sslCa !== '') {
                $driverOptions[$attrSslCa] = $sslCa;
            }
            if ($sslKey !== '') {
                $driverOptions[$attrSslKey] = $sslKey;
            }
            if ($sslCert !== '') {
                $driverOptions[$attrSslCert] = $sslCert;
            }
            if ($sslCipher !== '') {
                $driverOptions[$attrSslCipher] = $sslCipher;
            }

            $sslVerifyEnv = getenv('MYSQL_SSL_VERIFY_SERVER_CERT');
            if ($sslVerifyEnv === false || $sslVerifyEnv === '') {
                $sslVerify = $settings['ssl_verify'] ?? true;
            } else {
                $sslVerify = $sslVerifyEnv;
            }
            $driverOptions[$attrSslVerify] = filter_var($sslVerify, FILTER_VALIDATE_BOOLEAN);
        }

        $params = [
            'driver' => 'pdo_mysql',
            'host' => $host,
            'dbname' => $dbname,
            'user' => $user,
            'password' => $password,
            'charset' => 'utf8mb4',
            'driverOptions' => $driverOptions,
        ];

        if ($portRaw !== '' && is_numeric($portRaw)) {
            $params['port'] = (int)$portRaw;
        }

        return $params;
    }

    public function getConnection(): Connection
    {
        return $this->connection;
    }

    /**
     * Returns the underlying native PDO handle for legacy integrations.
     */
    public function getNativePdo(): PDO
    {
        $native = $this->connection->getNativeConnection();
        if (!$native instanceof PDO) {
            throw new RuntimeException('Expected PDO native connection.');
        }

        return $native;
    }

    /**
     * Executes a SELECT query and returns all rows as associative arrays.
     *
     * @param array<int|string, mixed> $params
     * @param array<int|string, ParameterType|ArrayParameterType|string> $types
     * @return list<array<string, mixed>>
     */
    public function fetchAll(string $sql, array $params = [], array $types = []): array
    {
        [$normParams, $normTypes] = $this->prepareParamsAndTypes($params, $types);

        try {
            return $this->connection->fetchAllAssociative($sql, $normParams, $normTypes);
        } catch (Throwable $e) {
            $this->logQueryFailure($e, $sql);
            throw $e;
        }
    }

    /**
     * Executes a SELECT query and returns all rows as zero-indexed arrays.
     *
     * @param array<int|string, mixed> $params
     * @param array<int|string, ParameterType|ArrayParameterType|string> $types
     * @return list<list<mixed>>
     */
    public function fetchAllNumeric(string $sql, array $params = [], array $types = []): array
    {
        [$normParams, $normTypes] = $this->prepareParamsAndTypes($params, $types);

        try {
            return $this->connection->fetchAllNumeric($sql, $normParams, $normTypes);
        } catch (Throwable $e) {
            $this->logQueryFailure($e, $sql);
            throw $e;
        }
    }

    /**
     * Executes a SELECT query and returns the first row as an associative array, or null if not found.
     *
     * @param array<int|string, mixed> $params
     * @param array<int|string, ParameterType|ArrayParameterType|string> $types
     * @return array<string, mixed>|null
     */
    public function fetchRow(string $sql, array $params = [], array $types = []): ?array
    {
        [$normParams, $normTypes] = $this->prepareParamsAndTypes($params, $types);

        try {
            $row = $this->connection->fetchAssociative($sql, $normParams, $normTypes);
            return $row === false ? null : $row;
        } catch (Throwable $e) {
            $this->logQueryFailure($e, $sql);
            throw $e;
        }
    }

    /**
     * Executes a SELECT query and returns the first row as a numeric array, or null if not found.
     *
     * @param array<int|string, mixed> $params
     * @param array<int|string, ParameterType|ArrayParameterType|string> $types
     * @return list<mixed>|null
     */
    public function fetchRowNumeric(string $sql, array $params = [], array $types = []): ?array
    {
        [$normParams, $normTypes] = $this->prepareParamsAndTypes($params, $types);

        try {
            $row = $this->connection->fetchNumeric($sql, $normParams, $normTypes);
            return $row === false ? null : $row;
        } catch (Throwable $e) {
            $this->logQueryFailure($e, $sql);
            throw $e;
        }
    }

    /**
     * Executes a SELECT query and returns the scalar value of the first column of the first row, or false.
     *
     * @param array<int|string, mixed> $params
     * @param array<int|string, ParameterType|ArrayParameterType|string> $types
     */
    public function fetchOne(string $sql, array $params = [], array $types = []): mixed
    {
        [$normParams, $normTypes] = $this->prepareParamsAndTypes($params, $types);

        try {
            return $this->connection->fetchOne($sql, $normParams, $normTypes);
        } catch (Throwable $e) {
            $this->logQueryFailure($e, $sql);
            throw $e;
        }
    }

    /**
     * Executes a SELECT query and returns the values of the first column as a list.
     *
     * @param array<int|string, mixed> $params
     * @param array<int|string, ParameterType|ArrayParameterType|string> $types
     * @return list<mixed>
     */
    public function fetchColumn(string $sql, array $params = [], array $types = []): array
    {
        [$normParams, $normTypes] = $this->prepareParamsAndTypes($params, $types);

        try {
            return $this->connection->fetchFirstColumn($sql, $normParams, $normTypes);
        } catch (Throwable $e) {
            $this->logQueryFailure($e, $sql);
            throw $e;
        }
    }

    /**
     * Executes an INSERT, UPDATE, DELETE, or DDL statement and returns the affected row count.
     *
     * @param array<int|string, mixed> $params
     * @param array<int|string, ParameterType|ArrayParameterType|string> $types
     */
    public function execute(string $sql, array $params = [], array $types = []): int
    {
        [$normParams, $normTypes] = $this->prepareParamsAndTypes($params, $types);

        try {
            return (int)$this->connection->executeStatement($sql, $normParams, $normTypes);
        } catch (Throwable $e) {
            $this->logQueryFailure($e, $sql);
            throw $e;
        }
    }

    /**
     * Executes a query and returns the raw Doctrine DBAL Result.
     *
     * @param array<int|string, mixed> $params
     * @param array<int|string, ParameterType|ArrayParameterType|string> $types
     */
    public function executeQuery(string $sql, array $params = [], array $types = []): Result
    {
        [$normParams, $normTypes] = $this->prepareParamsAndTypes($params, $types);

        try {
            return $this->connection->executeQuery($sql, $normParams, $normTypes);
        } catch (Throwable $e) {
            $this->logQueryFailure($e, $sql);
            throw $e;
        }
    }

    public function lastInsertId(): int|string
    {
        return $this->connection->lastInsertId();
    }

    /**
     * Executes a callable within a database transaction, committing on success and rolling back on failure.
     *
     * @template T
     * @param callable(Connection): T $callback
     * @return T
     */
    public function transactional(callable $callback): mixed
    {
        return $this->connection->transactional($callback);
    }

    public function beginTransaction(): bool
    {
        $this->connection->beginTransaction();
        return true;
    }

    public function commit(): bool
    {
        $this->connection->commit();
        return true;
    }

    public function rollBack(): bool
    {
        if (!$this->connection->isTransactionActive()) {
            return false;
        }

        $this->connection->rollBack();
        return true;
    }

    public function inTransaction(): bool
    {
        return $this->connection->isTransactionActive();
    }

    /**
     * Checks whether a column exists on a table in the active database schema.
     */
    public function hasColumn(string $table, string $column): bool
    {
        if ($table === '' || $column === '') {
            return false;
        }

        $target = strtolower($column);
        $columns = $this->connection->createSchemaManager()->introspectTableColumnsByUnquotedName($table);
        foreach ($columns as $col) {
            if (strtolower($col->getObjectName()->getIdentifier()->getValue()) === $target) {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks whether an index exists on a table in the active database schema.
     */
    public function hasIndex(string $table, string $indexName): bool
    {
        if ($table === '' || $indexName === '') {
            return false;
        }

        $target = strtolower($indexName);
        $indexes = $this->connection->createSchemaManager()->introspectTableIndexesByUnquotedName($table);
        foreach ($indexes as $index) {
            if (strtolower($index->getObjectName()->getIdentifier()->getValue()) === $target) {
                return true;
            }
        }

        return false;
    }

    /**
     * Executes a DDL/non-fatal SQL statement without throwing on failure.
     */
    public function tryExec(string $sql): bool
    {
        try {
            $this->connection->executeStatement($sql);
            return true;
        } catch (Throwable $e) {
            $this->logger->warning('Non-fatal SQL exec failed: ' . $e->getMessage(), ['sql' => $sql]);
            return false;
        }
    }

    public function close(): void
    {
        $this->connection->close();
    }

    public function isConnected(): bool
    {
        return $this->connection->isConnected();
    }

    /**
     * Normalizes parameter keys (stripping leading ':') and infers DBAL ParameterTypes.
     *
     * @param array<int|string, mixed> $params
     * @param array<int|string, ParameterType|ArrayParameterType|string> $types
     * @return array{0: array<int|string, mixed>, 1: array<int|string, ParameterType|ArrayParameterType|string>}
     */
    private function prepareParamsAndTypes(array $params, array $types): array
    {
        $normParams = [];
        $normTypes = [];

        foreach ($types as $key => $type) {
            $normKey = is_string($key) ? ltrim($key, ':') : $key;
            $normTypes[$normKey] = $type;
        }

        foreach ($params as $key => $value) {
            $normKey = is_string($key) ? ltrim($key, ':') : $key;
            $normParams[$normKey] = $value;

            if (!array_key_exists($normKey, $normTypes)) {
                $normTypes[$normKey] = $this->inferParameterType($value);
            }
        }

        return [$normParams, $normTypes];
    }

    private function inferParameterType(mixed $value): ParameterType|ArrayParameterType
    {
        if (is_int($value)) {
            return ParameterType::INTEGER;
        }
        if (is_bool($value)) {
            return ParameterType::BOOLEAN;
        }
        if ($value === null) {
            return ParameterType::NULL;
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                if (!is_int($item)) {
                    return ArrayParameterType::STRING;
                }
            }
            return ArrayParameterType::INTEGER;
        }

        return ParameterType::STRING;
    }

    private function logQueryFailure(Throwable $e, string $sql): void
    {
        $this->logger->critical('Database query exception: ' . $e->getMessage(), [
            'sql' => $sql,
        ]);
    }

    /**
     * @param list<string> $envKeys
     */
    private static function resolveStringOption(array $envKeys, mixed $settingValue, string $default): string
    {
        foreach ($envKeys as $envKey) {
            $envVal = getenv($envKey);
            if ($envVal !== false && $envVal !== '') {
                return (string)$envVal;
            }
        }

        if ($settingValue !== null && $settingValue !== '') {
            return (string)$settingValue;
        }

        return $default;
    }

    /**
     * @param list<string> $envKeys
     */
    private static function resolvePasswordOption(array $envKeys, mixed $settingValue): string
    {
        foreach ($envKeys as $envKey) {
            $envVal = getenv($envKey);
            if ($envVal !== false) {
                return (string)$envVal;
            }
        }

        return $settingValue !== null ? (string)$settingValue : '';
    }

    private static function resolveSslCaPath(string $sslCa): string
    {
        if (file_exists($sslCa)) {
            return $sslCa;
        }

        $appRoot = dirname(__DIR__, 2);
        $trimmed = ltrim($sslCa, '/');

        if (file_exists($appRoot . '/' . $trimmed)) {
            return $appRoot . '/' . $trimmed;
        }
        if (file_exists(__DIR__ . '/' . $trimmed)) {
            return __DIR__ . '/' . $trimmed;
        }

        return $sslCa;
    }

    private static function discoverSystemCaBundle(): string
    {
        $systemCaBundles = [
            '/etc/ssl/certs/ca-certificates.crt', // Debian / Ubuntu (Azure Web Apps Linux)
            '/etc/pki/tls/certs/ca-bundle.crt',     // RHEL / CentOS / AlmaLinux
            '/etc/ssl/ca-bundle.pem',              // openSUSE
            '/etc/ssl/cert.pem',                   // macOS / Alpine / FreeBSD
        ];

        foreach ($systemCaBundles as $caPath) {
            if (file_exists($caPath)) {
                return $caPath;
            }
        }

        return '';
    }
}
