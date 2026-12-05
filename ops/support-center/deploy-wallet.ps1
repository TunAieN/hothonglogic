param([switch] $Apply, [switch] $ItemInspection)
$ErrorActionPreference='Stop'
$op=Get-Content -LiteralPath 'C:\ProgramData\VietTrungOrder\MySQL\8.4\secrets\operator-credentials.dpapi.json' -Raw | ConvertFrom-Json
$secret=ConvertTo-SecureString $op.migration_password_dpapi
$ptr=[Runtime.InteropServices.Marshal]::SecureStringToBSTR($secret)
try {
    $env:SUPPORT_DEPLOY_USER=$op.migration_user
    $env:SUPPORT_DEPLOY_PASSWORD=[Runtime.InteropServices.Marshal]::PtrToStringBSTR($ptr)
    Push-Location (Join-Path $PSScriptRoot '..\..\logistics-backend')
    try {
        $taskArgs = @('scripts/support-wallet-deploy.php')
        if($Apply){ $taskArgs += '--apply' }
        if($ItemInspection){ $taskArgs += '--item-inspection' }
        & php @taskArgs
        if($LASTEXITCODE){ throw 'Support wallet deployment command failed' }
    } finally { Pop-Location }
} finally {
    [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($ptr)
    Remove-Item Env:SUPPORT_DEPLOY_USER,Env:SUPPORT_DEPLOY_PASSWORD -ErrorAction SilentlyContinue
}
