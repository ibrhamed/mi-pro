$ErrorActionPreference = 'Stop'
$taskName = 'MI-PRO-DailyBackup'
$phpExe   = 'C:\laragon\bin\php\php-8.3.37-Win32-vs16-x64\php.exe'
$root     = Split-Path -Parent $PSScriptRoot   # project folder = parent of scripts\ (no hard-coded drive)
$script   = Join-Path $root 'scripts\scheduled_backup.php'

$action  = New-ScheduledTaskAction -Execute $phpExe -Argument "`"$script`"" -WorkingDirectory $root
$trigger = New-ScheduledTaskTrigger -Daily -At 2:00AM
$settings = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -StartWhenAvailable

Register-ScheduledTask -TaskName $taskName -Action $action -Trigger $trigger -Settings $settings -Description 'MI PRO Daily MySQL Backup, SHA-256 & Restore Verification' -Force | Out-Null

$t = Get-ScheduledTask -TaskName $taskName
Write-Output ("REGISTERED TASK: " + $t.TaskName + " | State: " + $t.State + " | Schedule: Daily at 02:00 AM")
