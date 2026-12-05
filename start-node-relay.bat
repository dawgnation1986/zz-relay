@echo off
chcp 65001 >nul
title ZZ Node Relay 8788
cd /d "%~dp0server\node-relay"

set "NODE_RELAY_PORT=8788"
if "%NODE%"=="" set "NODE=node"

"%NODE%" src\index.js
if errorlevel 1 pause
