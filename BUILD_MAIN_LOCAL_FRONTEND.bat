@echo off
setlocal
echo Frontend-only maintenance. Stop main first. No backend/env/dependency/DB changes allowed.
set "VTO_PYTHON=%LOCALAPPDATA%\Programs\Python\Python312\python.exe"
if not exist "%VTO_PYTHON%" (echo Python prerequisite missing. & exit /b 2)
"%VTO_PYTHON%" "%~dp0ops\frontend_local.py" build
set "VTO_RESULT=%ERRORLEVEL%"
if not "%VTO_RESULT%"=="0" pause
exit /b %VTO_RESULT%
