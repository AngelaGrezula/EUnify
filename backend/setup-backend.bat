@echo off
REM ============================================================
REM  EUnify backend - first-time setup (Windows)
REM  Run this ONCE from C:\eunify\EUnify_Sprints_1-3\backend
REM ============================================================

echo.
echo [1/5] Resolving dependencies and creating composer.lock...
echo       (first run only - this is composer UPDATE, not INSTALL,
echo        because no lock file exists yet)
call composer update
if errorlevel 1 goto :failed

echo.
echo [2/5] Verifying no package carries a security advisory...
call composer audit
if errorlevel 1 (
  echo.
  echo  ^>^> composer audit reported an advisory. Do NOT bypass it.
  echo     Run: composer update
  echo     then re-run this script.
  goto :failed
)

echo.
echo [3/5] Creating .env ...
if not exist .env copy .env.example .env

echo.
echo [4/5] Generating application key...
call php artisan key:generate --ansi
if errorlevel 1 goto :failed

echo.
echo [5/5] Checking the database connection...
call php artisan db:show
if errorlevel 1 (
  echo.
  echo  ^>^> Could not reach the database. Open .env and set
  echo     DB_DATABASE, DB_USERNAME and DB_PASSWORD, then re-run.
  goto :failed
)

echo.
echo ============================================================
echo  SETUP COMPLETE
echo.
echo  composer.lock now exists. From here on, everyone on the
echo  team runs   composer install   (never composer update),
echo  so you all get the identical verified dependency set.
echo.
echo  Start the API with:
echo     php artisan serve --host=0.0.0.0
echo ============================================================
goto :eof

:failed
echo.
echo SETUP FAILED - fix the error above, then run this script again.
exit /b 1
