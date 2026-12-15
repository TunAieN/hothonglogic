@echo off
setlocal
echo Development HTTP/Vite on the existing approved fallback profile. Stop the active engine first.
set "VTO_PYTHON=%LOCALAPPDATA%\Programs\Python\Python312\python.exe"
if not exist "%VTO_PYTHON%" (echo Python prerequisite missing. & exit /b 2)
"%VTO_PYTHON%" "%~dp0ops\frontend_local.py" review-development
if errorlevel 1 (echo Development source not accepted. No engine was stopped. & pause & exit /b 1)
"%VTO_PYTHON%" "%~dp0ops\main_local.py" start --profile "%~dp0ops\runtime\private\main-local-fallback-profile.json" %*
exit /b %ERRORLEVEL%
