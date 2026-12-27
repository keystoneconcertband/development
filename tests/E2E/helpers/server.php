<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once __DIR__ . '/db.php';

$hostPort = $argv[1] ?? '127.0.0.1:8099';
$rootDir = dirname(__DIR__, 3);

$host = resolveTestEnv(['TEST_MYSQL_HOST', 'MYSQL_HOST', 'DB_HOST'], '127.0.0.1');
$port = resolveTestEnv(['TEST_MYSQL_PORT', 'MYSQL_PORT', 'DB_PORT'], '3306');
$user = resolveTestEnv(['TEST_MYSQL_USER', 'MYSQL_USER', 'DB_USER'], 'root');
$pass = resolveTestEnv(['TEST_MYSQL_PASSWORD', 'MYSQL_PASSWORD', 'DB_PASSWORD'], '');
$dbName = resolveTestEnv(['TEST_MYSQL_DATABASE', 'MYSQL_DATABASE'], 'kcb_test');

// Re-seed clean schema + synthetic data before starting the server
$pdo = connectTestPdo();
resetAndSeedDatabase($pdo);

$logDir = rtrim(sys_get_temp_dir(), '/\\') . '/kcb-e2e-logs-' . getmypid() . '/';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0775, true);
}

putenv("MYSQL_HOST={$host}");
putenv("MYSQL_PORT={$port}");
putenv("MYSQL_USER={$user}");
putenv("MYSQL_PASSWORD={$pass}");
putenv("MYSQL_DATABASE={$dbName}");
putenv('MYSQL_SSL=false');
putenv('APP_ENV=testing');
putenv("KCB_LOG_DIR={$logDir}");

passthru(sprintf('%s -S %s -t %s', escapeshellarg(PHP_BINARY), escapeshellarg($hostPort), escapeshellarg($rootDir)), $rc);
exit($rc);
