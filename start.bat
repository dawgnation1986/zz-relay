@echo off
chcp 65001 >nul
title ZZ 中转站
cd /d "%~dp0server"

set "PORT=%~1"
if "%PORT%"=="" set "PORT=8000"

set "PHP=D:\phpstudy\phpstudy_pro\Extensions\php\php8.2.9nts\php.exe"
if not exist "%PHP%" set "PHP=php"

echo ==========================================
echo   ZZ 中转站  http://127.0.0.1:%PORT%/_admin/
echo   用户控制台  http://127.0.0.1:%PORT%/console/
echo   并发模式：Node 反向代理 + 6 个 PHP worker
echo   按 Ctrl+C 停止服务
echo ==========================================
echo.

set "NODE=node"
where node >nul 2>nul
if not errorlevel 1 goto run_node

if exist "D:\node\node.exe" set "NODE=D:\node\node.exe" & goto run_node
if exist "C:\Program Files\nodejs\node.exe" set "NODE=C:\Program Files\nodejs\node.exe" & goto run_node
goto php_fallback

:run_node
set "PHP_BIN=%PHP%"
set "PORT=%PORT%"
set "PHP_WORKERS=6"
"%NODE%" proxy.mjs
goto :eof

:php_fallback
echo [提示] 没有找到 Node.js，回退到单进程 PHP 内置服务器；
echo        流式请求进行时后台页面可能会等待。
"%PHP%" -d output_buffering=0 -d max_execution_time=0 -S 0.0.0.0:%PORT% -t public server.php
