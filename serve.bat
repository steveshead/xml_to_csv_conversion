@echo off
rem Starts the drag-and-drop XML to CSV web interface on Windows.
rem Double-click this file, or run it from a Command Prompt.
rem
rem Options: set any of these in the same Command Prompt before running it.
rem   set PORT=9000        use a different port (default 8080)
rem   set MAX_UPLOAD=2G    raise the per-file upload limit (default 1G)
rem   set HOST=0.0.0.0     let others on the network reach it; they'll need a password:
rem   set APP_PASSWORD=... password others must enter (or set PUBLIC_ACCESS=true to allow anyone)

setlocal
cd /d "%~dp0web" || exit /b 1

if not defined HOST set "HOST=127.0.0.1"
if not defined PORT set "PORT=8080"
if not defined MAX_UPLOAD set "MAX_UPLOAD=1G"

where php >nul 2>nul
if errorlevel 1 (
  echo PHP was not found. Install PHP from https://windows.php.net/download
  echo and make sure php.exe is on your PATH, then run this again.
  pause
  exit /b 1
)

set "SHOWHOST=%HOST%"
if "%HOST%"=="0.0.0.0" set "SHOWHOST=localhost"
echo XML to CSV converter running at http://%SHOWHOST%:%PORT%  (close this window or press Ctrl+C to stop)

php -d upload_max_filesize=%MAX_UPLOAD% -d post_max_size=%MAX_UPLOAD% -d max_execution_time=0 -d max_input_time=-1 -d memory_limit=512M -S %HOST%:%PORT%
if errorlevel 1 pause
