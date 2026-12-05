@echo off
chcp 65001 >nul
title ZZ 中转站 - 实验版本
cd /d "%~dp0server"

set "PORT=%~1"
if "%PORT%"=="" set "PORT=8001"

set "PHP=D:\phpstudy\phpstudy_pro\Extensions\php\php8.2.9nts\php.exe"
if not exist "%PHP%" set "PHP=php"

echo ==========================================
echo   ZZ 中转站 - 实验版本
echo   后台管理  http://127.0.0.1:%PORT%/_admin/
echo   用户控制台  http://127.0.0.1:%PORT%/console/
echo   Node API  http://127.0.0.1:8788/v1
echo   网页服务：Node 反向代理 + 6 个 PHP worker
echo   按 Ctrl+C 停止网页服务；Node 中继请在单独窗口关闭
echo ==========================================
echo.

set "NODE=node"
where node >nul 2>nul
if not errorlevel 1 goto node_ready

if exist "D:\node\node.exe" set "NODE=D:\node\node.exe" & goto node_ready
if exist "C:\Program Files\nodejs\node.exe" set "NODE=C:\Program Files\nodejs\node.exe" & goto node_ready
goto php_fallback

:node_ready
call :ensure_node_relay
if errorlevel 1 (
  echo [警告] Node 中继没有就绪，继续启动网页服务；四个 API 仍由 PHP 处理。
) else (
  echo [OK] Node 中继已就绪。
)

set "PHP_BIN=%PHP%"
set "PORT=%PORT%"
set "PHP_WORKERS=6"
set "PHP_WORKER_PORT=18101"
"%NODE%" proxy.mjs
goto :eof

:ensure_node_relay
set "NODE_RELAY_PORT=8788"
powershell -NoProfile -Command "try { $r=Invoke-WebRequest -UseBasicParsing -Uri 'http://127.0.0.1:8788/health' -TimeoutSec 1; if ($r.StatusCode -eq 200) { exit 0 } } catch {}; exit 1"
if not errorlevel 1 (
  echo [OK] Node 中继已在 8788 运行，跳过启动。
  exit /b 0
)

echo [启动] Node 中继 8788...
start "ZZ Node Relay 8788" /min "%~dp0start-node-relay.bat"
for /l %%i in (1,1,20) do (
  timeout /t 1 /nobreak >nul
  powershell -NoProfile -Command "try { $r=Invoke-WebRequest -UseBasicParsing -Uri 'http://127.0.0.1:8788/health' -TimeoutSec 1; if ($r.StatusCode -eq 200) { exit 0 } } catch {}; exit 1"
  if not errorlevel 1 exit /b 0
)
exit /b 1

:php_fallback
echo [提示] 没有找到 Node.js，回退到单进程 PHP 内置服务器；
echo        流式请求进行时后台页面可能会等待；Node API 不会启动。
"%PHP%" -d output_buffering=0 -d max_execution_time=0 -S 0.0.0.0:%PORT% -t public server.php
