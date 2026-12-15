@echo off
setlocal
echo [MAIN LOCAL DEV/DEMO] Database3310. Final owner approval and all gates are required.
set "VTO_PYTHON=%LOCALAPPDATA%\Programs\Python\Python312\python.exe"
set "VTO_CONTROL=%~dp0ops\runtime\private\main-local-control"
if not exist "%VTO_PYTHON%" (echo Python3.12 prerequisite missing. No software installed. & exit /b 2)
if not exist "%VTO_CONTROL%" (echo Prepared private profile missing. No activation. & exit /b 2)
"%VTO_PYTHON%" "%~dp0ops\main_local.py" restart --profile "%~dp0ops\runtime\private\main-local-profile.json" --active-profile %* > "%VTO_CONTROL%\launcher-restart.log" 2>&1
set "VTO_RESULT=%ERRORLEVEL%"
type "%VTO_CONTROL%\launcher-restart.log"
echo Log: %VTO_CONTROL%\launcher-restart.log
if not "%VTO_RESULT%"=="0" if "%~1"=="" pause
exit /b %VTO_RESULT%
