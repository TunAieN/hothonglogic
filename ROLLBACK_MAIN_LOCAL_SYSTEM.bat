@echo off
setlocal
echo [RUNTIME-ONLY ROLLBACK] Preserves patched source, database3310 and Redis state. Owner-approved fallback required BEFORE any drain.
set "VTO_PYTHON=%LOCALAPPDATA%\Programs\Python\Python312\python.exe"
set "VTO_CONTROL=%~dp0ops\runtime\private\main-local-control"
if not exist "%VTO_PYTHON%" (echo Python3.12 prerequisite missing. & exit /b 2)
"%VTO_PYTHON%" "%~dp0ops\main_local.py" rollback --profile "%~dp0ops\runtime\private\main-local-profile.json" --rollback-profile "%~dp0ops\runtime\private\main-local-fallback-profile.json" %* > "%VTO_CONTROL%\launcher-rollback.log" 2>&1
set "VTO_RESULT=%ERRORLEVEL%"
type "%VTO_CONTROL%\launcher-rollback.log"
if not "%VTO_RESULT%"=="0" if "%~1"=="" pause
exit /b %VTO_RESULT%
