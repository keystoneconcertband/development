<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

function resolveTestEnv(array $keys, string $default): string
{
    foreach ($keys as $key) {
        $val = getenv($key);
        if ($val !== false && $val !== '') {
            return (string)$val;
        }
    }
    return $default;
}

function connectTestPdo(): PDO
{
    $host = resolveTestEnv(['TEST_MYSQL_HOST', 'MYSQL_HOST', 'DB_HOST'], '127.0.0.1');
    $port = resolveTestEnv(['TEST_MYSQL_PORT', 'MYSQL_PORT', 'DB_PORT'], '3306');
    $user = resolveTestEnv(['TEST_MYSQL_USER', 'MYSQL_USER', 'DB_USER'], 'root');
    $pass = resolveTestEnv(['TEST_MYSQL_PASSWORD', 'MYSQL_PASSWORD', 'DB_PASSWORD'], '');
    $dbName = resolveTestEnv(['TEST_MYSQL_DATABASE', 'MYSQL_DATABASE'], 'kcb_test');

    if (!preg_match('/^[a-zA-Z0-9_]+$/', $dbName) || (getenv('KCB_ALLOW_NON_TEST_DB') !== '1' && !str_ends_with(strtolower($dbName), '_test'))) {
        fwrite(STDERR, "Refusing to reset database '{$dbName}'.\n");
        exit(1);
    }

    $pdoOptions = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ];
    if ($dbName === 'kcb_test') {
        $pdo = new PDO("mysql:host={$host};port={$port};charset=utf8mb4", $user, $pass, $pdoOptions);
        $pdo->exec('CREATE DATABASE IF NOT EXISTS `kcb_test` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $pdo->exec('USE `kcb_test`');
    } else {
        $pdo = new PDO("mysql:host={$host};port={$port};dbname={$dbName};charset=utf8mb4", $user, $pass, $pdoOptions);
    }

    return $pdo;
}

function splitSqlStatements(string $sql): array
{
    $statements = [];
    $buffer = '';
    $inSingle = false;
    $inDouble = false;
    $inBacktick = false;
    $len = strlen($sql);

    for ($i = 0; $i < $len; $i++) {
        $ch = $sql[$i];
        $next = ($i + 1 < $len) ? $sql[$i + 1] : '';

        if (!$inSingle && !$inDouble && !$inBacktick) {
            if (($ch === '-' && $next === '-') || $ch === '#') {
                while ($i < $len && $sql[$i] !== "\n") {
                    $i++;
                }
                continue;
            }
            if ($ch === '/' && $next === '*') {
                $i += 2;
                while ($i < $len - 1 && !($sql[$i] === '*' && $sql[$i + 1] === '/')) {
                    $i++;
                }
                $i++;
                continue;
            }
        }

        if ($ch === '\\' && ($inSingle || $inDouble)) {
            $buffer .= $ch . $next;
            $i++;
            continue;
        }

        if ($ch === "'" && !$inDouble && !$inBacktick) {
            $inSingle = !$inSingle;
        } elseif ($ch === '"' && !$inSingle && !$inBacktick) {
            $inDouble = !$inDouble;
        } elseif ($ch === '`' && !$inSingle && !$inDouble) {
            $inBacktick = !$inBacktick;
        } elseif ($ch === ';' && !$inSingle && !$inDouble && !$inBacktick) {
            $stmt = trim($buffer);
            if ($stmt !== '') {
                $statements[] = $stmt;
            }
            $buffer = '';
            continue;
        }

        $buffer .= $ch;
    }

    $stmt = trim($buffer);
    if ($stmt !== '') {
        $statements[] = $stmt;
    }

    return $statements;
}

function resetAndSeedDatabase(PDO $pdo): void
{
    $rootDir = dirname(__DIR__, 3);
    foreach (['/tests/Fixtures/schema.sql', '/tests/Fixtures/seed.sql'] as $relPath) {
        $sql = file_get_contents($rootDir . $relPath);
        if ($sql === false) {
            throw new RuntimeException("Unable to read {$relPath}");
        }
        foreach (splitSqlStatements($sql) as $stmt) {
            $pdo->exec($stmt);
        }
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    $command = $argv[1] ?? '';
    $pdo = connectTestPdo();

    if ($command === 'reset') {
        resetAndSeedDatabase($pdo);
        echo "ok\n";
        exit(0);
    }

    if ($command === 'get-otp') {
        $email = $argv[2] ?? '';
        if ($email === '') {
            fwrite(STDERR, "Usage: php db.php get-otp <email>\n");
            exit(1);
        }
        $stmt = $pdo->prepare(
            'SELECT lc.auth_cd
             FROM kcb_login_cd lc
             JOIN kcb_email_address e ON e.member_uid = lc.KCB_Members_UID
             WHERE e.email_address = :email AND e.actv_flg = 1
             LIMIT 1'
        );
        $stmt->execute(['email' => $email]);
        $code = $stmt->fetchColumn();
        if ($code === false) {
            fwrite(STDERR, "No OTP found for {$email}\n");
            exit(1);
        }
        echo $code . "\n";
        exit(0);
    }

    fwrite(STDERR, "Unknown command: {$command}\n");
    exit(1);
}
