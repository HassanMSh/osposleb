# Schedule hourly backups or remove both known backup tasks.
$ErrorActionPreference = 'Stop'

$repoRoot = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
$backupScript = Join-Path $repoRoot 'scripts\backup.ps1'
$hourlyTaskName = if ($env:OSPOS_BACKUP_HOURLY_TASK_NAME) { $env:OSPOS_BACKUP_HOURLY_TASK_NAME } else { 'OSPOS hourly backup' }
$dailyTaskName = if ($env:OSPOS_BACKUP_DAILY_TASK_NAME) { $env:OSPOS_BACKUP_DAILY_TASK_NAME } else { 'OSPOS daily backup' }
$dataDirectory = if ($env:OSPOS_DATA_DIR) { $env:OSPOS_DATA_DIR } else { $null }
$removeTask = $false
$actionSelected = $false
$timeSet = $false
$dataDirectorySet = $false

# Print the scheduling commands.
function Show-Usage {
    Write-Output 'Use .\scripts\schedule-backup.ps1 [--hourly] [--data-directory <dir>] or --remove.'
}

# Remove a named task when it exists and return whether it was removed.
function Remove-BackupTask {
    param([string]$TaskName)

    $existingTask = Get-ScheduledTask -ErrorAction Stop | Where-Object { $_.TaskName -eq $TaskName } | Select-Object -First 1
    if ($null -eq $existingTask) { return $false }
    Unregister-ScheduledTask -TaskName $TaskName -Confirm:$false -ErrorAction Stop
    return $true
}

# Create a daily trigger with an hourly repetition using Task Scheduler's COM API.
function Register-HourlyBackupTask {
    param([string]$TaskName, [string]$Directory, [string]$ActionArguments, [string]$User)

    $service = New-Object -ComObject 'Schedule.Service'
    $service.Connect()
    $folder = $service.GetFolder('\')
    $definition = $service.NewTask(0)
    $definition.RegistrationInfo.Description = 'OSPOS hourly backup. Scheduled runs are limited to the configured Beirut opening hours.'
    $definition.RegistrationInfo.Author = $User
    $definition.Settings.Enabled = $true
    $definition.Settings.StartWhenAvailable = $true
    $definition.Settings.MultipleInstances = 2
    $definition.Settings.ExecutionTimeLimit = 'PT50M'
    $definition.Settings.DisallowStartIfOnBatteries = $false
    $definition.Settings.StopIfGoingOnBatteries = $false
    $definition.Settings.AllowDemandStart = $true

    $trigger = $definition.Triggers.Create(2)
    $trigger.StartBoundary = [DateTime]::Today.ToString('yyyy-MM-ddT00:00:00')
    $trigger.DaysInterval = 1
    $trigger.Enabled = $true
    $trigger.Repetition.Interval = 'PT1H'
    $trigger.Repetition.Duration = 'PT23H59M'
    $trigger.Repetition.StopAtDurationEnd = $false

    $action = $definition.Actions.Create(0)
    $action.Path = 'powershell.exe'
    $action.Arguments = $ActionArguments
    $action.WorkingDirectory = $Directory

    $definition.Principal.UserId = $User
    $definition.Principal.LogonType = 3
    $definition.Principal.RunLevel = 0
    $null = $folder.RegisterTaskDefinition($TaskName, $definition, 6, $User, $null, 3, $null)
}

for ($index = 0; $index -lt $args.Count; $index++) {
    switch ($args[$index]) {
        '--help' {
            Show-Usage
            exit 0
        }
        '--hourly' {
            if ($actionSelected) { throw 'Choose only one action.' }
            $actionSelected = $true
        }
        '--time' {
            if ($index + 1 -ge $args.Count) { throw '--time needs a value.' }
            if ($timeSet) { throw '--time was given more than once.' }
            $null = [string]$args[++$index]
            $timeSet = $true
        }
        '--data-directory' {
            if ($index + 1 -ge $args.Count) { throw '--data-directory needs a directory.' }
            if ($dataDirectorySet) { throw '--data-directory was given more than once.' }
            $dataDirectory = [string]$args[++$index]
            $dataDirectorySet = $true
        }
        '--remove' {
            if ($actionSelected) { throw 'Choose only one action.' }
            $actionSelected = $true
            $removeTask = $true
        }
        default { throw "Unknown option: $($args[$index])" }
    }
}

if ($timeSet) { Write-Output 'Note: --time is ignored; hourly backups use the opening-hours setting for one release.' }

if ($removeTask) {
    $removeErrors = @()
    foreach ($taskName in @($hourlyTaskName, $dailyTaskName)) {
        try {
            if (Remove-BackupTask -TaskName $taskName) { Write-Output "Removed the task '$taskName'." }
            else { Write-Output "The task '$taskName' does not exist." }
        } catch {
            $removeErrors += "${taskName}: $($_.Exception.Message)"
        }
    }
    if ($removeErrors.Count -gt 0) { throw "Could not remove every backup task: $($removeErrors -join '; ')" }
    exit 0
}

if ([string]::IsNullOrWhiteSpace($dataDirectory)) {
    Show-Usage
    throw 'Set OSPOS_DATA_DIR or pass --data-directory before scheduling a backup.'
}
if (-not (Test-Path -LiteralPath $dataDirectory -PathType Container)) {
    throw "Client data directory does not exist: $dataDirectory"
}
$dataDirectory = (Resolve-Path -LiteralPath $dataDirectory).Path
if (-not (Test-Path -LiteralPath (Join-Path $dataDirectory 'ospos.conf') -PathType Leaf)) {
    throw "Client data directory has no ospos.conf: $dataDirectory"
}

$quotedBackupScript = '"' + $backupScript + '"'
$quotedDataDirectory = '"' + $dataDirectory + '"'
$actionArguments = '-NoProfile -NonInteractive -ExecutionPolicy Bypass -WindowStyle Hidden -File ' + $quotedBackupScript + ' --data-directory ' + $quotedDataDirectory + ' --scheduled --wait-for-docker 300'
if ($env:OSPOS_DOCKER_NETWORK) {
    $quotedNetwork = '"' + $env:OSPOS_DOCKER_NETWORK + '"'
    $actionArguments += ' --network ' + $quotedNetwork
}
$currentUser = [Environment]::UserName
try { $currentUser = [Security.Principal.WindowsIdentity]::GetCurrent().Name } catch { $currentUser = [Environment]::UserName }

Register-HourlyBackupTask -TaskName $hourlyTaskName -Directory $repoRoot -ActionArguments $actionArguments -User $currentUser
try {
    if (Remove-BackupTask -TaskName $dailyTaskName) { Write-Output "Removed the old task '$dailyTaskName'." }
} catch {
    try { $null = Remove-BackupTask -TaskName $hourlyTaskName } catch { Write-Warning 'Could not remove the new hourly task after the old daily task failed to remove.' }
    throw "Could not remove the old daily task '$dailyTaskName'; the new hourly task was removed."
}
Write-Output "Scheduled '$hourlyTaskName' to repeat hourly throughout the day."
Write-Output 'The backup script skips hours outside OSPOS_BACKUP_FIRST_HOUR through OSPOS_BACKUP_LAST_HOUR.'
Write-Output 'Run this script with --remove to delete both backup tasks.'
