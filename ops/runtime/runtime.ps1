param(
 [Parameter(Mandatory)][ValidateSet('start','stop','restart','health','build','development','rollback')][string]$Action,
 [string]$ProfilePath = "$PSScriptRoot/private/main-profile.json",
 [string]$RollbackProfilePath,
 [switch]$NoBrowser
)
$ErrorActionPreference='Stop'
if($Action -eq 'development' -and !$PSBoundParameters.ContainsKey('ProfilePath')){$ProfilePath="$PSScriptRoot/private/development-profile.json"}
if($Action -eq 'rollback' -and !$RollbackProfilePath){$RollbackProfilePath="$PSScriptRoot/private/development-profile.json"}
if($PSVersionTable.PSVersion.Major -lt 7){throw 'PowerShell 7 is required. Install/select it separately; this launcher installs nothing.'}
$python=Join-Path $env:LOCALAPPDATA 'Programs/Python/Python312/python.exe'
if(!(Test-Path -LiteralPath $python)){throw 'Independent Python3.12 is missing. No Codex executable is used; select an installed supported Python first.'}
if(!(Test-Path -LiteralPath $ProfilePath)){throw "Runtime profile is not configured: $ProfilePath. Main activation requires the consolidated release approval and verified prerequisites."}
$argsList=@("$PSScriptRoot/runtime.py",$Action,'--profile',$ProfilePath)
if($RollbackProfilePath){$argsList+=@('--rollback-profile',$RollbackProfilePath)}
if($NoBrowser){$argsList+='--no-browser'}
& $python @argsList
if($LASTEXITCODE -ne 0){throw "Runtime action failed ($LASTEXITCODE). Admissions remain closed on a failed start; inspect the private profile log."}
