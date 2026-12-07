@echo off
chcp 65001 >nul
title MI PRO — Server (http://127.0.0.1:8085)
rem RN-016: the live server runs from the runtime copy D:\mi-pro\_workspace\live (deploy with scripts\Deploy-Live.ps1), never from this dev folder.
echo Starting MI PRO (live copy D:\mi-pro\_workspace\live) on http://127.0.0.1:8085 ...
echo Default login: admin / admin123
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0scripts\Start-Live.ps1"
if errorlevel 1 (
  echo Failed to start the live server - see storage\logs\server_8085.log
  pause
  exit /b 1
)
start "" http://127.0.0.1:8085
pause
