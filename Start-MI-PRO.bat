@echo off
chcp 65001 >nul
title MI PRO — Server (http://127.0.0.1:8085)
echo Starting MI PRO on http://127.0.0.1:8085 ...
echo Default login: admin / admin123
start "" http://127.0.0.1:8085
"C:\laragon\bin\php\php-8.3.37-Win32-vs16-x64\php.exe" -S 127.0.0.1:8085 -t "%~dp0public" "%~dp0public\index.php"
pause
