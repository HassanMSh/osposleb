$ErrorActionPreference = 'Stop'

$repoRoot = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
$scheduleScript = Join-Path $repoRoot 'scripts\schedule-backup.ps1'
$backupScript = Join-Path $repoRoot 'scripts\backup.ps1'
$suffix = [Guid]::NewGuid().ToString('N').Substring(0, 8)
$hourlyName = "OSPOS hourly backup test $suffix"
$dailyName = "OSPOS daily backup test $suffix"
$tempRoot = Join-Path $env:TEMP "ospos-backup-schedule-test-$suffix"
$client = Join-Path $tempRoot 'client'
$fakeBin = Join-Path $tempRoot 'bin'
$dockerCalled = Join-Path $tempRoot 'docker-called.txt'
$originalEnvironment = @{}
foreach ($name in @('OSPOS_BACKUP_HOURLY_TASK_NAME', 'OSPOS_BACKUP_DAILY_TASK_NAME', 'OSPOS_BACKUP_NOW_EPOCH', 'OSPOS_SHOP_LOCK_HELD', 'OSPOS_DATA_DIR', 'OSPOS_TEST_DOCKER_LOG', 'PATH')) {
    $originalEnvironment[$name] = [Environment]::GetEnvironmentVariable($name, 'Process')
}

# Remove a task only when the task name belongs to this test.
function Remove-TestTask {
    param([string]$TaskName)

    if (Get-ScheduledTask -TaskName $TaskName -ErrorAction SilentlyContinue) {
        Unregister-ScheduledTask -TaskName $TaskName -Confirm:$false -ErrorAction Stop
    }
}

# Register an old-style daily task so the hourly installer must remove it.
function Register-TestDailyTask {
    param([string]$TaskName)

    $user = [Security.Principal.WindowsIdentity]::GetCurrent().Name
    $service = New-Object -ComObject 'Schedule.Service'
    $service.Connect()
    $folder = $service.GetFolder('\')
    $definition = $service.NewTask(0)
    $definition.RegistrationInfo.Description = 'Temporary old-style daily task for backup scheduling tests.'
    $definition.Principal.UserId = $user
    $definition.Principal.LogonType = 3
    $definition.Principal.RunLevel = 0
    $definition.Settings.Enabled = $true
    $trigger = $definition.Triggers.Create(2)
    $trigger.StartBoundary = [DateTime]::Today.AddHours(23).AddMinutes(30).ToString('yyyy-MM-ddTHH:mm:ss')
    $trigger.DaysInterval = 1
    $action = $definition.Actions.Create(0)
    $action.Path = 'cmd.exe'
    $action.Arguments = '/c exit 0'
    $null = $folder.RegisterTaskDefinition($TaskName, $definition, 6, $user, $null, 3, $null)
}

# Run the real parsed lock function against simultaneous callers and verify one owner per round.
function Invoke-LockCollisionTest {
    param(
        [string]$ScriptPath,
        [string]$FunctionName,
        [string]$DataDirectory
    )

    $tokens = $null
    $parseErrors = $null
    $scriptAst = [System.Management.Automation.Language.Parser]::ParseFile($ScriptPath, [ref]$tokens, [ref]$parseErrors)
    if ($parseErrors.Count -gt 0) { throw "Could not parse $ScriptPath for $FunctionName." }
    $functionAst = $scriptAst.FindAll({ param($node) $node -is [System.Management.Automation.Language.FunctionDefinitionAst] -and $node.Name -eq $FunctionName }, $true) | Select-Object -First 1
    if ($null -eq $functionAst) { throw "Could not find $FunctionName in $ScriptPath." }
    $functionText = $functionAst.Extent.Text
    $workerScript = @'
$ErrorActionPreference = 'Stop'
$script:dataDirectory = $args[0]
$script:scheduled = $false
$script:shopLockOwned = $false
$script:restoreLockOwned = $false
$script:restoreMarkerOwner = $false
. ([ScriptBlock]::Create($args[3]))
$null = $args[1].Signal()
$args[2].Wait()
$failure = ''
try { if ($args[4] -eq 'Enter-BackupLock') { Enter-BackupLock } else { Enter-RestoreLock } } catch { $failure = $_.Exception.Message }
# Two owners can disturb each other while they write the owner files, so the flag counts and not the error.
if ($script:shopLockOwned -or $script:restoreLockOwned) { "owned:$failure" } else { 'blocked' }
'@

    $pool = [RunspaceFactory]::CreateRunspacePool(1, 8)
    $pool.Open()
    try {
        for ($round = 1; $round -le 300; $round++) {
            $lockDirectory = Join-Path $DataDirectory '.shop-command.lock'
            if (Test-Path -LiteralPath $lockDirectory) { Remove-Item -LiteralPath $lockDirectory -Recurse -Force }
            $startSignal = New-Object -TypeName System.Threading.ManualResetEventSlim -ArgumentList $false
            $readySignal = New-Object -TypeName System.Threading.CountdownEvent -ArgumentList 8
            $workers = @()
            for ($contender = 0; $contender -lt 8; $contender++) {
                $worker = [PowerShell]::Create()
                $worker.RunspacePool = $pool
                $null = $worker.AddScript($workerScript).AddArgument($DataDirectory).AddArgument($readySignal).AddArgument($startSignal).AddArgument($functionText).AddArgument($FunctionName)
                $workers += [pscustomobject]@{ PowerShell = $worker; Handle = $worker.BeginInvoke() }
            }
            $readySignal.Wait()
            $startSignal.Set()
            $ownedCount = 0
            $ownerFailure = ''
            foreach ($worker in $workers) {
                $result = @($worker.PowerShell.EndInvoke($worker.Handle))
                foreach ($line in $result) {
                    if ([string]$line -like 'owned:*') { $ownedCount++; $ownerFailure += ([string]$line).Substring(6) }
                }
                $worker.PowerShell.Dispose()
            }
            $startSignal.Dispose()
            $readySignal.Dispose()
            if ($ownedCount -ne 1) { throw "$FunctionName collision round $round had $ownedCount owners; expected 1." }
            if ($ownerFailure) { throw "$FunctionName collision round $round stopped its owner: $ownerFailure" }
            if ($round -eq 300) {
                foreach ($ownerFile in @('pid', 'host', 'command', 'started', 'started_epoch')) {
                    if (-not (Test-Path -LiteralPath (Join-Path $lockDirectory $ownerFile) -PathType Leaf)) {
                        throw "$FunctionName collision winner is missing owner file $ownerFile."
                    }
                }
            }
            Remove-Item -LiteralPath $lockDirectory -Recurse -Force
        }
    } finally {
        $pool.Close()
        $pool.Dispose()
    }
    if (@(Get-ChildItem -LiteralPath $DataDirectory -Directory -Filter '.shop-command.lock.*' -ErrorAction SilentlyContinue).Count -gt 0) {
        throw "$FunctionName collision test left a temporary lock folder behind."
    }
}

# Confirm an old empty lock still gives manual backups the existing refusal message.
function Test-ManualBackupHeldLock {
    param([string]$ScriptPath, [string]$DataDirectory)

    $tokens = $null
    $parseErrors = $null
    $scriptAst = [System.Management.Automation.Language.Parser]::ParseFile($ScriptPath, [ref]$tokens, [ref]$parseErrors)
    if ($parseErrors.Count -gt 0) { throw "Could not parse $ScriptPath for the held-lock check." }
    $functionAst = $scriptAst.FindAll({ param($node) $node -is [System.Management.Automation.Language.FunctionDefinitionAst] -and $node.Name -eq 'Enter-BackupLock' }, $true) | Select-Object -First 1
    if ($null -eq $functionAst) { throw 'Could not find Enter-BackupLock for the held-lock check.' }
    $script:dataDirectory = $DataDirectory
    $script:scheduled = $false
    $script:shopLockOwned = $false
    . ([ScriptBlock]::Create($functionAst.Extent.Text))
    try {
        Enter-BackupLock
        throw 'Manual backup unexpectedly acquired an old empty lock.'
    } catch {
        if ($_.Exception.Message -ne 'Shop_lock_held_age_unknown_clear_stale_lock_with_shop_unlock_pid_unknown_host_unknown_command_unknown') { throw }
    }
}

try {
    New-Item -ItemType Directory -Path $client, $fakeBin -Force | Out-Null
    New-Item -ItemType Directory -Path (Join-Path $client 'backups'), (Join-Path $client 'uploads'), (Join-Path $client 'secrets') -Force | Out-Null
    Set-Content -LiteralPath (Join-Path $client 'ospos.conf') -Value @(
        "OSPOS_BACKUP_DESTINATION='backups'",
        'OSPOS_BACKUP_FIRST_HOUR=8',
        'OSPOS_BACKUP_LAST_HOUR=23'
    ) -Encoding ASCII
    Set-Content -LiteralPath (Join-Path $client 'secrets\app.env') -Value 'database.default.database=ospos' -Encoding ASCII
    Set-Content -LiteralPath (Join-Path $fakeBin 'docker.cmd') -Value @(
        '@echo off',
        'echo called %*>>"%OSPOS_TEST_DOCKER_LOG%"',
        'exit /b 0'
    ) -Encoding ASCII

    $env:OSPOS_BACKUP_HOURLY_TASK_NAME = $hourlyName
    $env:OSPOS_BACKUP_DAILY_TASK_NAME = $dailyName
    $env:OSPOS_DATA_DIR = $client
    $env:OSPOS_TEST_DOCKER_LOG = $dockerCalled
    $env:OSPOS_SHOP_LOCK_HELD = $null
    $env:PATH = "$fakeBin;$($originalEnvironment['PATH'])"
    Invoke-LockCollisionTest -ScriptPath (Join-Path $repoRoot 'scripts\backup.ps1') -FunctionName 'Enter-BackupLock' -DataDirectory $client
    Invoke-LockCollisionTest -ScriptPath (Join-Path $repoRoot 'scripts\restore.ps1') -FunctionName 'Enter-RestoreLock' -DataDirectory $client
    New-Item -ItemType Directory -Path (Join-Path $client '.shop-command.lock') | Out-Null
    Test-ManualBackupHeldLock -ScriptPath $backupScript -DataDirectory $client
    Remove-Item -LiteralPath (Join-Path $client '.shop-command.lock') -Recurse -Force
    Register-TestDailyTask -TaskName $dailyName

    & powershell.exe -NoProfile -ExecutionPolicy Bypass -File $scheduleScript --data-directory $client
    if ($LASTEXITCODE -ne 0) { throw "schedule-backup.ps1 failed with exit code $LASTEXITCODE." }
    $hourlyTask = Get-ScheduledTask -TaskName $hourlyName -ErrorAction Stop
    if ($hourlyTask.Triggers.Count -ne 1) { throw 'Hourly task must have one daily trigger.' }
    if ($hourlyTask.Triggers[0].Repetition.Interval -ne 'PT1H') { throw 'Hourly task repetition interval is not PT1H.' }
    if ([string]$hourlyTask.Settings.MultipleInstances -notin @('IgnoreNew', '2')) { throw 'Hourly task MultipleInstances is not IgnoreNew.' }
    if (-not $hourlyTask.Settings.StartWhenAvailable) { throw 'Hourly task does not start when available.' }
    if ([string]$hourlyTask.Settings.ExecutionTimeLimit -notin @('PT50M', '00:50:00')) { throw 'Hourly task execution time limit is not 50 minutes.' }
    if ($hourlyTask.Actions[0].Arguments -notmatch '--scheduled') { throw 'Hourly task action does not pass --scheduled.' }
    if ($hourlyTask.Actions[0].Arguments -notmatch '--wait-for-docker 300') { throw 'Hourly task action does not wait up to 300 seconds for Docker.' }
    if (Get-ScheduledTask -TaskName $dailyName -ErrorAction SilentlyContinue) { throw 'The old-style daily task was not removed.' }

    & powershell.exe -NoProfile -ExecutionPolicy Bypass -File $scheduleScript --remove
    if ($LASTEXITCODE -ne 0) { throw "schedule-backup.ps1 --remove failed with exit code $LASTEXITCODE." }
    if (Get-ScheduledTask -TaskName $hourlyName -ErrorAction SilentlyContinue) { throw 'The hourly task remains after --remove.' }
    if (Get-ScheduledTask -TaskName $dailyName -ErrorAction SilentlyContinue) { throw 'The daily task remains after --remove.' }

    $outsideEpoch = [DateTimeOffset]::Parse('2026-12-15T02:00:00Z').ToUnixTimeSeconds()
    $env:OSPOS_BACKUP_NOW_EPOCH = [string]$outsideEpoch
    & powershell.exe -NoProfile -ExecutionPolicy Bypass -File $backupScript --data-directory $client --scheduled --wait-for-docker 300
    if ($LASTEXITCODE -ne 0) { throw "Outside-hours scheduled backup exited with $LASTEXITCODE." }
    $outsideLine = Get-Content -LiteralPath (Join-Path $client 'backups\backup.log') -Tail 1
    if ($outsideLine -notmatch 'result=skipped .*message=outside_opening_hours$') { throw "Outside-hours run did not log the expected skip: $outsideLine" }
    if (Test-Path -LiteralPath $dockerCalled) { throw 'Outside-hours run invoked Docker.' }

    New-Item -ItemType Directory -Path (Join-Path $client '.shop-command.lock') -Force | Out-Null
    $insideEpoch = [DateTimeOffset]::Parse('2026-12-15T12:00:00Z').ToUnixTimeSeconds()
    $env:OSPOS_BACKUP_NOW_EPOCH = [string]$insideEpoch
    & powershell.exe -NoProfile -ExecutionPolicy Bypass -File $backupScript --data-directory $client --scheduled --wait-for-docker 300
    if ($LASTEXITCODE -ne 0) { throw "Held-lock scheduled backup exited with $LASTEXITCODE." }
    $lockLine = Get-Content -LiteralPath (Join-Path $client 'backups\backup.log') -Tail 1
    if ($lockLine -notmatch 'result=skipped .*message=shop_lock_held$') { throw "Held-lock run did not log the expected skip: $lockLine" }
    if (Test-Path -LiteralPath $dockerCalled) { throw 'Held-lock run invoked Docker.' }

    # An in-hours run passes the opening hours to the container, which tells the app when to warn (#381).
    Remove-Item -LiteralPath (Join-Path $client '.shop-command.lock') -Recurse -Force
    & powershell.exe -NoProfile -ExecutionPolicy Bypass -File $backupScript --data-directory $client --scheduled --wait-for-docker 300
    if (-not (Test-Path -LiteralPath $dockerCalled)) { throw 'In-hours run did not invoke Docker.' }
    $runLine = Get-Content -LiteralPath $dockerCalled | Where-Object { $_ -match ' run ' } | Select-Object -Last 1
    if ($runLine -notmatch '--first-hour 8 --last-hour 23') { throw "In-hours run did not pass the opening hours: $runLine" }

    Write-Output 'Windows backup schedule tests passed.'
} finally {
    try { Remove-TestTask -TaskName $hourlyName } catch { Write-Warning "Could not remove test task $hourlyName`: $_" }
    try { Remove-TestTask -TaskName $dailyName } catch { Write-Warning "Could not remove test task $dailyName`: $_" }
    foreach ($name in $originalEnvironment.Keys) {
        [Environment]::SetEnvironmentVariable($name, $originalEnvironment[$name], 'Process')
    }
    # A warning only: a cleanup error here would hide the reason of a failed test.
    try { if (Test-Path -LiteralPath $tempRoot) { Remove-Item -LiteralPath $tempRoot -Recurse -Force } } catch { Write-Warning "Could not remove $tempRoot`: $_" }
}
