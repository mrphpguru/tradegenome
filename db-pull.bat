@echo off
REM One-click pull of the online database into local (see config/dbpull.php).
REM Double-click this file, or run `composer db:pull`.
cd /d "%~dp0"
php artisan db:pull %*
echo.
pause
