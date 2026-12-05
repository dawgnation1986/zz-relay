<?php

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

// 未安装时先显示安装引导，避免缺少 .env / APP_KEY 时直接返回 500。
$serverRoot = dirname(__DIR__);
$envPath = $serverRoot.'/.env';
$lockPath = $serverRoot.'/storage/app/install.lock';

$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$requestPath = (string) preg_replace('#/+#', '/', $requestPath);
$scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
$basePath = str_replace('\\', '/', dirname($scriptName));
$basePath = rtrim($basePath, '/.');
if ($basePath === '.') {
    $basePath = '';
}
$installPath = $basePath.'/install';

if ($requestPath === $installPath) {
    header('Location: '.$installPath.'/', true, 302);
    exit;
}

if (str_starts_with($requestPath, $installPath.'/')) {
    $installer = __DIR__.'/install/index.php';
    if (is_file($installer)) {
        $_SERVER['SCRIPT_NAME'] = $installPath.'/index.php';
        $_SERVER['PHP_SELF'] = $installPath.'/index.php';
        require $installer;
        exit;
    }
}

$envContent = is_file($envPath) ? @file_get_contents($envPath) : false;
$hasAppKey = is_string($envContent) && preg_match('/^APP_KEY=\s*[^\s#]+/m', $envContent) === 1;
$installInProgress = is_file($serverRoot.'/storage/app/install.in-progress');
$configured = is_file($envPath) && (is_file($lockPath) || (! $installInProgress && $hasAppKey));

if (! $configured) {
    require __DIR__.'/install-notice.php';
    exit;
}

// Determine if the application is in maintenance mode...
if (file_exists($maintenance = __DIR__.'/../storage/framework/maintenance.php')) {
    require $maintenance;
}

// Register the Composer autoloader...
require __DIR__.'/../vendor/autoload.php';

// Bootstrap Laravel and handle the request...
/** @var Application $app */
$app = require_once __DIR__.'/../bootstrap/app.php';

$app->handleRequest(Request::capture());
