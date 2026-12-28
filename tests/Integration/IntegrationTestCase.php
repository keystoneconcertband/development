<?php
declare(strict_types=1);

namespace KCB\Tests\Integration;

use KCBPublicDb;
use KcbDatabase;
use KcbLogger;
use MemberDB;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

abstract class IntegrationTestCase extends TestCase
{
    protected static ?PDO $pdo = null;
    protected static bool $dbAvailable = false;
    protected static string $dbSkipReason = '';

    /** @var resource|null */
    protected static $serverProcess = null;
    protected static ?string $serverBaseUrl = null;
    protected static string $testLogDir = '';

    /** @var array<string, string|false> */
    private static array $originalEnv = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        foreach ([
            'MYSQL_HOST',
            'MYSQL_PORT',
            'MYSQL_USER',
            'MYSQL_PASSWORD',
            'MYSQL_DATABASE',
            'MYSQL_SSL',
            'APP_ENV',
            'CRON_SECRET',
            'APPSETTING_CRON_KEY',
            'KCB_LOG_DIR',
        ] as $key) {
            self::$originalEnv[$key] = getenv($key);
        }

        self::$testLogDir = rtrim(sys_get_temp_dir(), '/\\') . '/kcb-integration-logs-' . getmypid() . '/';
        if (!is_dir(self::$testLogDir)) {
            @mkdir(self::$testLogDir, 0775, true);
        }
        putenv('KCB_LOG_DIR=' . self::$testLogDir);
        $_ENV['KCB_LOG_DIR'] = self::$testLogDir;
        KcbLogger::resetInstance();
        KcbLogger::getInstance()->setLogDir(self::$testLogDir);

        $host = self::resolveEnv(['TEST_MYSQL_HOST', 'MYSQL_HOST', 'DB_HOST'], '127.0.0.1');
        $port = self::resolveEnv(['TEST_MYSQL_PORT', 'MYSQL_PORT', 'DB_PORT'], '3306');
        $user = self::resolveEnv(['TEST_MYSQL_USER', 'MYSQL_USER', 'DB_USER'], 'root');
        $pass = self::resolveEnv(['TEST_MYSQL_PASSWORD', 'MYSQL_PASSWORD', 'DB_PASSWORD'], '');
        $dbName = self::resolveEnv(['TEST_MYSQL_DATABASE', 'MYSQL_DATABASE'], 'kcb_test');

        $allowNonTestDb = getenv('KCB_ALLOW_NON_TEST_DB') === '1';
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $dbName) || (!$allowNonTestDb && !str_ends_with(strtolower($dbName), '_test'))) {
            self::$dbAvailable = false;
            self::$dbSkipReason = "Refusing to reset database '{$dbName}'. Set TEST_MYSQL_DATABASE to an alphanumeric name ending in _test (or KCB_ALLOW_NON_TEST_DB=1).";
            return;
        }

        try {
            $pdoOptions = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_TIMEOUT => 3,
            ];
            if ($dbName === 'kcb_test') {
                $serverDsn = "mysql:host={$host};port={$port};charset=utf8mb4";
                $pdo = new PDO($serverDsn, $user, $pass, $pdoOptions);
                $pdo->exec('CREATE DATABASE IF NOT EXISTS `kcb_test` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
                $pdo->exec('USE `kcb_test`');
            } else {
                $dbDsn = "mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4";
                $pdo = new PDO($dbDsn, $user, $pass, $pdoOptions);
            }

            self::$pdo = $pdo;
            self::$dbAvailable = true;

            putenv("MYSQL_HOST={$host}");
            putenv("MYSQL_PORT={$port}");
            putenv("MYSQL_USER={$user}");
            putenv("MYSQL_PASSWORD={$pass}");
            putenv("MYSQL_DATABASE={$dbName}");
            putenv('MYSQL_SSL=false');
            putenv('APP_ENV=testing');
            putenv('CRON_SECRET=kcb-integration-cron-secret');
            putenv('APPSETTING_CRON_KEY=kcb-integration-cron-secret');

            $_ENV['MYSQL_HOST'] = $host;
            $_ENV['MYSQL_PORT'] = $port;
            $_ENV['MYSQL_USER'] = $user;
            $_ENV['MYSQL_PASSWORD'] = $pass;
            $_ENV['MYSQL_DATABASE'] = $dbName;
            $_ENV['MYSQL_SSL'] = 'false';
            $_ENV['CRON_SECRET'] = 'kcb-integration-cron-secret';
            $_ENV['APPSETTING_CRON_KEY'] = 'kcb-integration-cron-secret';

            KcbDatabase::resetInstance();
        } catch (PDOException $e) {
            self::$dbAvailable = false;
            self::$dbSkipReason = 'Integration MySQL database not reachable: ' . $e->getMessage();
        }
    }

    public static function tearDownAfterClass(): void
    {
        self::stopTestServer();
        KcbDatabase::resetInstance();
        self::$pdo = null;

        foreach (self::$originalEnv as $key => $val) {
            if ($val === false) {
                putenv($key);
                unset($_ENV[$key]);
            } else {
                putenv($key . '=' . $val);
                $_ENV[$key] = $val;
            }
        }

        if (self::$testLogDir !== '' && is_dir(self::$testLogDir)) {
            foreach (glob(self::$testLogDir . '{.*,*}', GLOB_BRACE) ?: [] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
            @rmdir(self::$testLogDir);
        }

        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (!self::$dbAvailable || self::$pdo === null) {
            $this->markTestSkipped(self::$dbSkipReason ?: 'Integration MySQL database not available.');
        }

        $this->resetDatabase();
    }

    protected function resetDatabase(): void
    {
        $rootDir = dirname(__DIR__, 2);
        self::executeSqlFile(self::$pdo, $rootDir . '/tests/Fixtures/schema.sql');
        self::executeSqlFile(self::$pdo, $rootDir . '/tests/Fixtures/seed.sql');

        KCBPublicDb::clearScheduleCache();
        KCBPublicDb::clearHomepageMessagesCache();
        MemberDB::clearPublicMembersCache();
    }

    protected static function ensureTestServerRunning(): string
    {
        if (self::$serverBaseUrl !== null && self::$serverProcess !== null) {
            return self::$serverBaseUrl;
        }

        $probeSocket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($probeSocket === false) {
            self::fail("Unable to allocate ephemeral port for built-in PHP test server: {$errstr}");
        }
        $address = stream_socket_get_name($probeSocket, false);
        fclose($probeSocket);

        $port = (int)substr((string)$address, strrpos((string)$address, ':') + 1);
        $rootDir = dirname(__DIR__, 2);
        $cmd = sprintf('%s -S 127.0.0.1:%d -t %s', escapeshellarg(PHP_BINARY), $port, escapeshellarg($rootDir));

        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', '/dev/null', 'w'],
            2 => ['file', '/dev/null', 'w'],
        ];

        $process = proc_open($cmd, $descriptors, $pipes, $rootDir);
        if (!is_resource($process)) {
            self::fail('Failed to start built-in PHP server for integration tests.');
        }

        self::$serverProcess = $process;
        self::$serverBaseUrl = "http://127.0.0.1:{$port}";

        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $conn = @stream_socket_client("tcp://127.0.0.1:{$port}", $eNo, $eStr, 0.2);
            if ($conn !== false) {
                fclose($conn);
                return self::$serverBaseUrl;
            }
            usleep(50000);
        }

        self::stopTestServer();
        self::fail("Built-in PHP test server did not start listening on 127.0.0.1:{$port} within 5s.");
    }

    protected static function stopTestServer(): void
    {
        if (is_resource(self::$serverProcess)) {
            @proc_terminate(self::$serverProcess);
            @proc_close(self::$serverProcess);
        }
        self::$serverProcess = null;
        self::$serverBaseUrl = null;
    }

    /**
     * Perform an HTTP request against the built-in PHP test server.
     *
     * @param array<string, mixed> $options keys: headers (array), form (array), body (string), cookies (array by-ref)
     * @return array{status: int, headers: array<string, string[]>, cookies: array<string, string>, body: string}
     */
    protected function httpRequest(string $method, string $path, array $options = []): array
    {
        $baseUrl = self::ensureTestServerRunning();
        $url = rtrim($baseUrl, '/') . '/' . ltrim($path, '/');

        $headers = [];
        foreach ($options['headers'] ?? [] as $k => $v) {
            $headers[strtolower((string)$k)] = (string)$k . ': ' . (string)$v;
        }

        $cookieJar = $options['cookies'] ?? [];
        if (!empty($cookieJar) && !isset($headers['cookie'])) {
            $pairs = [];
            foreach ($cookieJar as $name => $val) {
                $pairs[] = $name . '=' . $val;
            }
            $headers['cookie'] = 'Cookie: ' . implode('; ', $pairs);
        }

        $bodyContent = '';
        if (isset($options['form']) && is_array($options['form'])) {
            $bodyContent = http_build_query($options['form']);
            if (!isset($headers['content-type'])) {
                $headers['content-type'] = 'Content-Type: application/x-www-form-urlencoded';
            }
        } elseif (isset($options['body'])) {
            $bodyContent = (string)$options['body'];
        }

        $contextOptions = [
            'http' => [
                'method' => strtoupper($method),
                'header' => implode("\r\n", array_values($headers)),
                'content' => $bodyContent,
                'ignore_errors' => true,
                'follow_location' => 0,
                'timeout' => 10,
            ],
        ];

        $context = stream_context_create($contextOptions);
        $rawBody = @file_get_contents($url, false, $context);
        $responseHeaders = $http_response_header ?? [];

        $status = 0;
        $parsedHeaders = [];
        $parsedCookies = $cookieJar;

        foreach ($responseHeaders as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $status = (int)$m[1];
                continue;
            }
            $colonPos = strpos($line, ':');
            if ($colonPos !== false) {
                $name = strtolower(trim(substr($line, 0, $colonPos)));
                $value = trim(substr($line, $colonPos + 1));
                $parsedHeaders[$name][] = $value;

                if ($name === 'set-cookie' && preg_match('/^([^=;\s]+)=([^;]*)/', $value, $cm)) {
                    $parsedCookies[$cm[1]] = $cm[2];
                }
            }
        }

        return [
            'status' => $status,
            'headers' => $parsedHeaders,
            'cookies' => $parsedCookies,
            'body' => $rawBody === false ? '' : $rawBody,
        ];
    }

    /**
     * @param string[] $keys
     */
    private static function resolveEnv(array $keys, string $default): string
    {
        foreach ($keys as $key) {
            $val = getenv($key);
            if ($val !== false && $val !== '') {
                return (string)$val;
            }
            if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
                return (string)$_ENV[$key];
            }
        }
        return $default;
    }

    private static function executeSqlFile(PDO $pdo, string $path): void
    {
        $sql = file_get_contents($path);
        if ($sql === false) {
            self::fail("Unable to read SQL fixture: {$path}");
        }

        $statements = self::splitSqlStatements($sql);
        foreach ($statements as $stmt) {
            if ($stmt !== '') {
                $pdo->exec($stmt);
            }
        }
    }

    /**
     * Splits SQL script on semicolons outside quoted strings and comments.
     *
     * @return string[]
     */
    private static function splitSqlStatements(string $sql): array
    {
        $statements = [];
        $buffer = '';
        $inSingleQuote = false;
        $inDoubleQuote = false;
        $inBacktick = false;
        $length = strlen($sql);

        for ($i = 0; $i < $length; $i++) {
            $ch = $sql[$i];
            $next = ($i + 1 < $length) ? $sql[$i + 1] : '';

            // Skip single-line comments when not inside a quote
            if (!$inSingleQuote && !$inDoubleQuote && !$inBacktick) {
                if (($ch === '-' && $next === '-') || $ch === '#') {
                    while ($i < $length && $sql[$i] !== "\n") {
                        $i++;
                    }
                    continue;
                }
                if ($ch === '/' && $next === '*') {
                    $i += 2;
                    while ($i < $length - 1 && !($sql[$i] === '*' && $sql[$i + 1] === '/')) {
                        $i++;
                    }
                    $i++;
                    continue;
                }
            }

            if ($ch === '\\' && ($inSingleQuote || $inDoubleQuote)) {
                $buffer .= $ch . $next;
                $i++;
                continue;
            }

            if ($ch === "'" && !$inDoubleQuote && !$inBacktick) {
                $inSingleQuote = !$inSingleQuote;
            } elseif ($ch === '"' && !$inSingleQuote && !$inBacktick) {
                $inDoubleQuote = !$inDoubleQuote;
            } elseif ($ch === '`' && !$inSingleQuote && !$inDoubleQuote) {
                $inBacktick = !$inBacktick;
            } elseif ($ch === ';' && !$inSingleQuote && !$inDoubleQuote && !$inBacktick) {
                $trimmed = trim($buffer);
                if ($trimmed !== '') {
                    $statements[] = $trimmed;
                }
                $buffer = '';
                continue;
            }

            $buffer .= $ch;
        }

        $trimmed = trim($buffer);
        if ($trimmed !== '') {
            $statements[] = $trimmed;
        }

        return $statements;
    }
}
