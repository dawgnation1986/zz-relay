<?php

/**
 * PHP 内置服务器路由脚本（生产环境请使用 Nginx / Apache）。
 * 启动：php -S 127.0.0.1:8000 -t public server.php
 */

$uri = urldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/');
$uri = preg_replace('#/+#', '/', $uri);
$query = $_SERVER['QUERY_STRING'] ?? '';
$_SERVER['REQUEST_URI'] = $uri.($query !== '' ? '?'.$query : '');
$file = __DIR__.'/public'.$uri;

// 未安装时优先交给 public/index.php 显示安装引导，避免根目录的 index.html 抢先返回。
$needsInstallGuide = ! is_file(__DIR__.'/.env') || is_file(__DIR__.'/storage/app/install.in-progress');
if ($uri === '/' && $needsInstallGuide) {
    require __DIR__.'/public/index.php';

    return true;
}

if ($uri !== '/' && file_exists($file) && ! is_dir($file)) {
    return false;
}

// 目录入口：/console/ 与 /_admin/ 直接返回各自的 index.html
if ($uri !== '/' && is_dir($file)) {
    $index = rtrim($file, '/').'/index.html';
    if (is_file($index)) {
        header('Content-Type: text/html; charset=utf-8');
        readfile($index);

        return true;
    }

    // 目录内有 index.php 时交给它处理，例如 /install/ 安装向导。
    $indexPhp = rtrim($file, '/').'/index.php';
    if (is_file($indexPhp)) {
        require $indexPhp;

        return true;
    }
}

require_once __DIR__.'/public/index.php';
