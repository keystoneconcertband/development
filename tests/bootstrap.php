<?php
declare(strict_types=1);

if (!defined('KCB_TESTING')) {
    define('KCB_TESTING', true);
}

$rootDir = dirname(__DIR__);
require_once $rootDir . '/vendor/autoload.php';
require_once $rootDir . '/includes/asset.php';

date_default_timezone_set('America/New_York');

$_SERVER['SERVER_NAME'] = $_SERVER['SERVER_NAME'] ?? 'localhost';
$_SERVER['REMOTE_ADDR'] = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

$kcbTestLogDir = rtrim(sys_get_temp_dir(), '/\\') . '/kcb-phpunit-logs-' . getmypid() . '/';
if (!is_dir($kcbTestLogDir)) {
    @mkdir($kcbTestLogDir, 0775, true);
}
if (!defined('KCB_LOG_DIR')) {
    define('KCB_LOG_DIR', $kcbTestLogDir);
}

if (class_exists('KcbLogger')) {
    KcbLogger::getInstance()->setLogDir($kcbTestLogDir);
}
