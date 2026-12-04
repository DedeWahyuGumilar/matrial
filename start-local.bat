@echo off
title TB Sumber Jaya - Local Server (MySQL 8.4 + Laravel)
echo ========================================================
echo   Menyalakan TB Sumber Jaya Multi-Cabang (Local Mode)
echo ========================================================

set "PHP_DIR=C:\laragon\bin\php\php-8.3.30-Win32-vs16-x64"
set "MYSQL_DIR=C:\laragon\bin\mysql\mysql-8.4.3-winx64"
set "PATH=%PHP_DIR%;%MYSQL_DIR%\bin;%PATH%"

tasklist /FI "IMAGENAME eq mysqld.exe" 2>NUL | find /I /N "mysqld.exe">NUL
if "%ERRORLEVEL%"=="1" (
    echo [1/2] Menyalakan MySQL 8.4 di latar belakang...
    start "MySQL 8.4" /MIN "%MYSQL_DIR%\bin\mysqld.exe" --defaults-file="%MYSQL_DIR%\my.ini" --console
    timeout /t 3 /nobreak >NUL
) else (
    echo [1/2] MySQL 8.4 sudah berjalan.
)

echo [2/2] Menjalankan Laravel Server di http://127.0.0.1:8000 ...
echo Buka browser ke: http://127.0.0.1:8000
echo Tekan Ctrl+C untuk menghentikan server web.
echo.
cd /d "%~dp0toko_core"
"%PHP_DIR%\php.exe" artisan serve --host=127.0.0.1 --port=8000
