param([Parameter(ValueFromRemainingArguments=$true)][string[]] $PhpArgs)
$ErrorActionPreference='Stop'
Add-Type -AssemblyName System.Security
$qa = Get-Content -LiteralPath 'C:\ProgramData\VietTrungOrder\MySQL\QA-8.4\secrets\qa-credentials.dpapi.json' -Raw | ConvertFrom-Json
$bytes = [Security.Cryptography.ProtectedData]::Unprotect([Convert]::FromBase64String($qa.runner_password_dpapi), $null, [Security.Cryptography.DataProtectionScope]::CurrentUser)
$names = @('DB_PASSWORD','DB_CONNECTION','DB_HOST','DB_PORT','DB_DATABASE','DB_USERNAME','APP_ENV','APP_CONFIG_CACHE','TEST_DATABASE_NAME','TEST_DATABASE_HOST','TEST_DATABASE_PORT','TEST_DATABASE_USERNAME')
$before=@{}
foreach($name in $names){ $before[$name]=[Environment]::GetEnvironmentVariable($name) }
try {
    $env:DB_PASSWORD=[Text.Encoding]::UTF8.GetString($bytes)
    $env:APP_ENV='testing'; $env:APP_CONFIG_CACHE='bootstrap/cache/config.qa.php'
    $env:DB_CONNECTION='mysql'; $env:DB_HOST='127.0.0.1'; $env:DB_PORT='3311'; $env:DB_DATABASE='logistics_system_test'; $env:DB_USERNAME='viettrung_qa_runner'
    $env:TEST_DATABASE_NAME='logistics_system_test'; $env:TEST_DATABASE_HOST='127.0.0.1'; $env:TEST_DATABASE_PORT='3311'; $env:TEST_DATABASE_USERNAME='viettrung_qa_runner'
    if ($PhpArgs -contains 'serve') {
        $env:BUSINESS_WRITES_ENABLED='true'; $env:FINANCIAL_WRITES_ENABLED='true'
        $env:APP_URL='http://127.0.0.1:8025'; $env:SESSION_COOKIE='viettrung_support_wallet_qa'
        $env:SESSION_DRIVER='file'
        $env:LARAVEL_STORAGE_PATH='storage/qa'; $env:VIEW_COMPILED_PATH='storage/qa/framework/views'
        $env:CORS_ALLOWED_ORIGINS='http://127.0.0.1:5190,http://127.0.0.1:5191'
        $env:SANCTUM_STATEFUL_DOMAINS='127.0.0.1:5190,127.0.0.1:5191'
    }
    Push-Location (Join-Path $PSScriptRoot '..\..\logistics-backend')
    try { & php @PhpArgs; $result=$LASTEXITCODE } finally { Pop-Location }
} finally {
    [Array]::Clear($bytes,0,$bytes.Length)
    foreach($name in $names){ [Environment]::SetEnvironmentVariable($name,$before[$name]) }
}
exit $result
