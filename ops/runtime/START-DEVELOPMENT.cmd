@echo off
setlocal
set "VTO_PWSH=%ProgramFiles%\PowerShell\7\pwsh.exe"
if not exist "%VTO_PWSH%" (
 echo PowerShell 7 is required at a stable installed location. No software was installed.
 exit /b 2
)
"%VTO_PWSH%" -NoProfile -File "%~dp0runtime.ps1" -Action development %*
exit /b %errorlevel%
