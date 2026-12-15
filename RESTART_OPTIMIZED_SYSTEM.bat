@echo off
setlocal
echo [QA ONLY] Original project source; database3311. Main3310 is unchanged and not activated.
set "VTO_PYTHON=%LOCALAPPDATA%\Programs\Python\Python312\python.exe"
if not exist "%VTO_PYTHON%" (
 echo Python3.12 is required. No software was installed.
 exit /b 2
)
"%VTO_PYTHON%" "%~dp0ops\native_local.py" restart --profile "%~dp0.codex-artifacts\original-source-integration-20261211\private\qa-profile.json" %*
if errorlevel 1 (
 echo Action blocked. No persistence reset or unrelated service stop.
 pause
 exit /b 1
)
