# Only the exchange-rate reference command is registered. No backup or SePay task is modified.
$ErrorActionPreference = 'Stop'
$taskName = 'VietTrung-ExchangeRates-ReferenceSync'
$project = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '../../logistics-backend')).Path
$php = (Get-Command php.exe -ErrorAction Stop).Source
if (Get-ScheduledTask -TaskName $taskName -ErrorAction SilentlyContinue) {
    Get-ScheduledTask -TaskName $taskName | Select-Object TaskName, State
    exit 0
}
$existing = Get-ScheduledTask | Where-Object { $_.Actions.Arguments -match 'exchange-rates:sync|artisan.*schedule:(run|work)' }
if ($existing) { throw 'Existing Laravel/exchange-rate host schedule found; do not register a duplicate.' }
$action = New-ScheduledTaskAction -Execute $php -Argument 'artisan exchange-rates:sync' -WorkingDirectory $project
$trigger = New-ScheduledTaskTrigger -Once -At ((Get-Date).AddMinutes(1)) -RepetitionInterval (New-TimeSpan -Hours 1)
$settings = New-ScheduledTaskSettingsSet -StartWhenAvailable -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Minutes 3) -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries
$principal = New-ScheduledTaskPrincipal -UserId ([Security.Principal.WindowsIdentity]::GetCurrent().Name) -LogonType Interactive -RunLevel Limited
Register-ScheduledTask -TaskName $taskName -Action $action -Trigger $trigger -Settings $settings -Principal $principal -Description 'Hourly reference-only CNY/VND sync. Customer rates change only under approved application policy.' | Select-Object TaskName, State
