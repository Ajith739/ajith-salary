@echo off
setlocal enabledelayedexpansion

echo ============================================
echo   MyFinance - Local Development Server
echo ============================================
echo.

REM 1. Locate PHP executable (PATH first, then common XAMPP locations)
set "PHP_BIN="
where php >nul 2>&1
if %ERRORLEVEL%==0 (
    for /f "delims=" %%i in ('where php') do (
        set "PHP_BIN=%%i"
        goto :found_php
    )
)

if exist "C:\xampp\php\php.exe" (
    set "PHP_BIN=C:\xampp\php\php.exe"
    goto :found_php
)

if exist "D:\xampp\php\php.exe" (
    set "PHP_BIN=D:\xampp\php\php.exe"
    goto :found_php
)

echo [ERROR] PHP was not found in your PATH or C:\xampp\php\php.exe.
echo Please install PHP 8.1+ or XAMPP and add PHP to your system PATH.
pause
exit /b 1

:found_php
echo [OK] Using PHP: "%PHP_BIN%"

REM 2. Verify PDO MySQL extension
"%PHP_BIN%" -m | findstr /i "pdo_mysql" >nul 2>&1
if not %ERRORLEVEL%==0 (
    echo [ERROR] The PHP pdo_mysql extension is not enabled.
    echo Enable "extension=pdo_mysql" in your php.ini and restart.
    pause
    exit /b 1
)
echo [OK] PHP pdo_mysql extension is enabled.

REM 3. Check local environment configuration (.env or .env.local)
if not exist ".env" (
    if not exist ".env.local" (
        echo.
        echo [WARN] No .env or .env.local file found.
        if exist ".env.local.example" (
            echo Creating .env from .env.local.example...
            copy /Y ".env.local.example" ".env" >nul
            echo [OK] Created .env with local XAMPP defaults (127.0.0.1 / root / empty password).
            echo      Edit .env if your MySQL credentials differ.
        ) else (
            echo [ERROR] Missing .env and .env.local.example. Create .env before starting.
            pause
            exit /b 1
        )
    )
) else (
    echo [OK] Loaded configuration from .env
)

REM 4. Verify public directory exists
if not exist "public\index.php" (
    echo [ERROR] public\index.php not found. Run this script from the project root directory.
    pause
    exit /b 1
)

echo.
echo Starting PHP development server at http://localhost:8000
echo Press Ctrl+C to stop the server.
echo.
"%PHP_BIN%" -S localhost:8000 -t public
