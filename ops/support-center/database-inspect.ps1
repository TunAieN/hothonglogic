$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.Security
function Unprotect-TaskSecret([string] $value) {
    $bytes = [Security.Cryptography.ProtectedData]::Unprotect([Convert]::FromBase64String($value), $null, [Security.Cryptography.DataProtectionScope]::CurrentUser)
    try { [Text.Encoding]::UTF8.GetString($bytes) } finally { [Array]::Clear($bytes, 0, $bytes.Length) }
}
$prod = Get-Content -LiteralPath 'C:\ProgramData\VietTrungOrder\MySQL\8.4\secrets\operator-credentials.dpapi.json' -Raw | ConvertFrom-Json
$qa = Get-Content -LiteralPath 'C:\ProgramData\VietTrungOrder\MySQL\QA-8.4\secrets\qa-credentials.dpapi.json' -Raw | ConvertFrom-Json
try {
    $secure = ConvertTo-SecureString $prod.migration_password_dpapi
    $pointer = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
    try { $env:MYSQL_PWD = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($pointer) } finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($pointer) }
    & mysql --protocol=TCP --host=127.0.0.1 --port=3310 "--user=$($prod.migration_user)" --batch --execute='SELECT @@port,@@server_uuid,CURRENT_USER(); SHOW GRANTS;'
    if ($LASTEXITCODE) { throw 'Production read-only inspection failed' }
    $env:MYSQL_PWD = Unprotect-TaskSecret $qa.admin_password_dpapi
    & mysql --protocol=TCP --host=127.0.0.1 --port=3311 "--user=$($qa.admin_user)" --batch --execute='SELECT @@port,@@server_uuid,CURRENT_USER(); SHOW GRANTS; SHOW DATABASES;'
    if ($LASTEXITCODE) { throw 'QA read-only inspection failed' }
} finally { Remove-Item Env:MYSQL_PWD -ErrorAction SilentlyContinue }
