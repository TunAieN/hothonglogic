$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.Security
$root = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '..\..\.codex-artifacts\support-center-20261204'))
New-Item -ItemType Directory -Path $root -Force | Out-Null
$operator = [Security.Principal.WindowsIdentity]::GetCurrent().Name
& icacls.exe $root /inheritance:r /grant:r 'SYSTEM:(OI)(CI)(F)' 'BUILTIN\Administrators:(OI)(CI)(F)' "$operator`:(OI)(CI)(F)" | Out-Null
if ($LASTEXITCODE) { throw 'Backup ACL failed' }
$stamp = Get-Date -Format 'yyyyMMdd-HHmmss'
$dir = Join-Path $root $stamp
New-Item -ItemType Directory -Path $dir | Out-Null
$prod = Get-Content -LiteralPath 'C:\ProgramData\VietTrungOrder\MySQL\8.4\secrets\operator-credentials.dpapi.json' -Raw | ConvertFrom-Json
$secure = ConvertTo-SecureString $prod.migration_password_dpapi
$pointer = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
$bin = 'C:\Program Files\VietTrungOrder\MySQL\8.4.3\bin'
$backup = Join-Path $dir 'logistics_system.sql'
$roundtrip = Join-Path $dir 'restored.sql'
$data = Join-Path $dir 'restore-data'
$dumpOptions = @('--protocol=TCP','--host=127.0.0.1','--single-transaction','--quick','--routines','--triggers','--events','--hex-blob','--set-gtid-purged=OFF','--no-tablespaces','--default-character-set=utf8mb4','--skip-comments','--skip-dump-date','--order-by-primary')
try {
    $env:MYSQL_PWD = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($pointer)
    & "$bin\mysqldump.exe" @dumpOptions --port=3310 "--user=$($prod.migration_user)" "--result-file=$backup" logistics_system
    if ($LASTEXITCODE -or (Get-Item -LiteralPath $backup).Length -lt 1024) { throw 'Production backup failed' }
    Remove-Item Env:MYSQL_PWD
    $sql = [IO.File]::ReadAllText($backup)
    if ($sql -match '(?im)^\s*(USE\s|CREATE DATABASE\s)') { throw 'Unsafe cross-schema directive in dump' }
    New-Item -ItemType Directory -Path $data | Out-Null
    & "$bin\mysqld.exe" --no-defaults --initialize-insecure "--basedir=C:\Program Files\VietTrungOrder\MySQL\8.4.3" "--datadir=$data" --console 2> (Join-Path $dir 'initialize.log')
    if ($LASTEXITCODE) { throw 'Restore instance initialization failed' }
    $server = Start-Process -FilePath "$bin\mysqld.exe" -ArgumentList @('--no-defaults', '"--basedir=C:\Program Files\VietTrungOrder\MySQL\8.4.3"', "`"--datadir=$data`"", '--port=3312', '--bind-address=127.0.0.1', '--mysqlx=OFF', '--character-set-server=utf8mb4', '--collation-server=utf8mb4_unicode_ci', '--skip-log-bin', '--event-scheduler=OFF', "`"--log-error=$dir\restore-error.log`"") -WindowStyle Hidden -PassThru
    $ready = $false
    for ($i=0; $i -lt 30; $i++) {
        & "$bin\mysqladmin.exe" --protocol=TCP --host=127.0.0.1 --port=3312 --user=root ping 2>$null | Out-Null
        if (-not $LASTEXITCODE) { $ready=$true; break }
        Start-Sleep -Milliseconds 500
    }
    if (-not $ready) { throw 'Restore instance not ready' }
    & "$bin\mysql.exe" --protocol=TCP --host=127.0.0.1 --port=3312 --user=root --execute='CREATE DATABASE logistics_system CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
    if ($LASTEXITCODE) { throw 'Restore schema creation failed' }
    # Redirect through Process stdin, never shell interpolation or a production target.
    $psi = [Diagnostics.ProcessStartInfo]::new("$bin\mysql.exe")
    $psi.Arguments = '--protocol=TCP --host=127.0.0.1 --port=3312 --user=root --default-character-set=utf8mb4 logistics_system'
    $psi.UseShellExecute=$false; $psi.RedirectStandardInput=$true
    $psi.StandardInputEncoding = [Text.UTF8Encoding]::new($false)
    $import = [Diagnostics.Process]::Start($psi)
    $import.StandardInput.Write($sql); $import.StandardInput.Close(); $import.WaitForExit()
    if ($import.ExitCode) { throw 'Restore import failed' }
    & "$bin\mysqldump.exe" @dumpOptions --port=3312 --user=root "--result-file=$roundtrip" logistics_system
    if ($LASTEXITCODE) { throw 'Roundtrip export failed' }
    $hash = (Get-FileHash -LiteralPath $backup -Algorithm SHA256).Hash
    $restoredHash = (Get-FileHash -LiteralPath $roundtrip -Algorithm SHA256).Hash
    # MySQL versions differ in redundant column CHARACTER SET rendering. Normalize
    # only column definitions; INSERT data, constraints and every other byte remain checked.
    $normalize = { param($path) ([IO.File]::ReadAllLines($path) | ForEach-Object { if ($_ -match '^\s+`') { $_ -replace ' CHARACTER SET utf8mb4 COLLATE utf8mb4_', ' COLLATE utf8mb4_' } else { $_ } }) -join "`n" }
    $expected = & $normalize $backup
    $actual = & $normalize $roundtrip
    if ($expected -cne $actual) { throw 'Restored schema/data differs from backup after redundant charset normalization' }
    $manifest = [ordered]@{ backup=$backup; bytes=(Get-Item -LiteralPath $backup).Length; sha256=$hash; restored_sha256=$restoredHash; restore_port=3312; restore_verified=$true; comparison='All SQL identical except redundant column CHARACTER SET utf8mb4 rendering'; created_at=(Get-Date).ToString('o') }
    $manifest | ConvertTo-Json | Set-Content -LiteralPath (Join-Path $dir 'manifest.json') -Encoding utf8
    Copy-Item -LiteralPath (Join-Path $dir 'manifest.json') -Destination (Join-Path $root 'verified-backup.json')
    $manifest | ConvertTo-Json
} finally {
    Remove-Item Env:MYSQL_PWD -ErrorAction SilentlyContinue
    [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($pointer)
    if ($server -and -not $server.HasExited) {
        & "$bin\mysqladmin.exe" --protocol=TCP --host=127.0.0.1 --port=3312 --user=root shutdown 2>$null | Out-Null
    }
}
