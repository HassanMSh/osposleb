$ErrorActionPreference = 'Stop'

$repoRoot = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
$projectName = if ($env:COMPOSE_PROJECT_NAME) { $env:COMPOSE_PROJECT_NAME } else { Split-Path -Leaf $repoRoot }
$network = if ($env:OSPOS_DOCKER_NETWORK) { $env:OSPOS_DOCKER_NETWORK } else { $projectName + '_app_net' }
$dbHost = if ($env:OSPOS_DB_HOST) { $env:OSPOS_DB_HOST } else { 'mysql' }
$dataDirectory = if ($env:OSPOS_DATA_DIR) { $env:OSPOS_DATA_DIR } else { $null }
$dataDirectoryArg = $null
$networkArg = $null
$waitForDocker = 0
$destinationArg = $null
$uploadsArg = $null
$envArg = $null
$configArg = $null
$configValue = $null
$configDestination = $null
$configDestinationName = $null
$configuredLegacyKeep = '1'
$configuredKeepHourly = '24'
$configuredKeepDaily = '7'
$configuredKeepWeekly = '4'
$configuredKeepMonthly = '6'
$configuredManualDays = '30'
$configuredFirstHour = 8
$configuredLastHour = 23
$configuredCopyTo = ''
$copyDirectory = $null
$destination = $null
$logFile = $null
$launcherFailureLogged = $false
$destinationSet = $false
$uploadsSet = $false
$envSet = $false
$dataDirectorySet = $false
$networkSet = $false
$waitForDockerSet = $false
$scheduled = $false
$kindArg = $null
$rollbackProtect = $null
$shopLockDirectory = $null
$shopLockOwned = $false

# Read one client setting without executing the config file.
function Read-ConfiguredValue {
    param([string]$Path, [string]$Key, [switch]$Required)

    $pattern = '^\s*' + [regex]::Escape($Key) + '\s*=\s*(.*)$'
    $matchingLines = @(Get-Content -LiteralPath $Path | Where-Object {
        $_ -match $pattern
    })
    if ($matchingLines.Count -gt 1) { throw "The config file contains more than one value for $Key." }
    if ($Required -and $matchingLines.Count -ne 1) { throw "The config file must contain one value for $Key." }
    if ($matchingLines.Count -eq 0) { return [pscustomobject]@{ Found = $false; Value = '' } }

    $line = [string]$matchingLines[0]
    if ($line -match $pattern) {
        $raw = [string]$Matches[1]
    } else {
        throw "Invalid $Key in $Path."
    }
    $raw = $raw.Trim()
    if ($raw.StartsWith("'")) {
        if (-not $raw.EndsWith("'")) { throw "Invalid $Key in $Path." }
        $value = $raw.Substring(1, $raw.Length - 2)
    } elseif ($raw.StartsWith('"')) {
        if (-not $raw.EndsWith('"')) { throw "Invalid $Key in $Path." }
        $value = $raw.Substring(1, $raw.Length - 2)
    } else {
        $value = ($raw -split '#', 2)[0].Trim()
    }
    return [pscustomobject]@{ Found = $true; Value = $value }
}

# Read and validate the client backup destination before choosing the log path.
function Read-ClientBackupDestination {
    $setting = Read-ConfiguredValue -Path $configArg -Key 'OSPOS_BACKUP_DESTINATION' -Required
    $script:configValue = $setting.Value
    if ([string]::IsNullOrWhiteSpace($configValue)) { throw 'OSPOS_BACKUP_DESTINATION must not be empty.' }
    if ([System.IO.Path]::IsPathRooted($configValue) -or $configValue -match '(^|[\\/])\.\.([\\/]|$)' -or $configValue -in @('.', '..')) {
        throw 'OSPOS_BACKUP_DESTINATION must be a safe path relative to the client directory.'
    }
    $script:configDestinationName = $configValue
    $script:configDestination = Join-Path $dataDirectory $configValue
}

# Read and validate client retention and copy settings after the log path is known.
function Read-ClientBackupOptions {
    $setting = Read-ConfiguredValue -Path $configArg -Key 'OSPOS_BACKUP_KEEP'
    if ($setting.Found) {
        if ($setting.Value -notmatch '^[0-9]+$') { throw 'OSPOS_BACKUP_KEEP must be a non-negative integer.' }
        $script:configuredLegacyKeep = $setting.Value
    }

    $settings = @(
        @{ Key = 'OSPOS_BACKUP_KEEP_HOURLY'; Variable = 'configuredKeepHourly' },
        @{ Key = 'OSPOS_BACKUP_KEEP_DAILY'; Variable = 'configuredKeepDaily' },
        @{ Key = 'OSPOS_BACKUP_KEEP_WEEKLY'; Variable = 'configuredKeepWeekly' },
        @{ Key = 'OSPOS_BACKUP_KEEP_MONTHLY'; Variable = 'configuredKeepMonthly' },
        @{ Key = 'OSPOS_BACKUP_KEEP_MANUAL_DAYS'; Variable = 'configuredManualDays' }
    )
    foreach ($entry in $settings) {
        $setting = Read-ConfiguredValue -Path $configArg -Key $entry.Key
        if ($setting.Found) {
            if ($setting.Value -notmatch '^[0-9]+$') { throw "$($entry.Key) must be a non-negative integer." }
            Set-Variable -Name $entry.Variable -Value $setting.Value -Scope Script
        }
    }
    $setting = Read-ConfiguredValue -Path $configArg -Key 'OSPOS_BACKUP_FIRST_HOUR'
    if ($setting.Found) {
        if ($setting.Value -notmatch '^(?:[0-9]|1[0-9]|2[0-3])$') { throw 'OSPOS_BACKUP_FIRST_HOUR must be a number from 0 to 23.' }
        $script:configuredFirstHour = [int]$setting.Value
    }
    $setting = Read-ConfiguredValue -Path $configArg -Key 'OSPOS_BACKUP_LAST_HOUR'
    if ($setting.Found) {
        if ($setting.Value -notmatch '^(?:[0-9]|1[0-9]|2[0-3])$') { throw 'OSPOS_BACKUP_LAST_HOUR must be a number from 0 to 23.' }
        $script:configuredLastHour = [int]$setting.Value
    }

    $setting = Read-ConfiguredValue -Path $configArg -Key 'OSPOS_BACKUP_COPY_TO'
    if ($setting.Found) {
        $script:configuredCopyTo = $setting.Value
        if ($configuredCopyTo -and $configuredCopyTo -notmatch '^[A-Za-z]:[\\/]' -and $configuredCopyTo -notmatch '^\\\\[^\\]+\\[^\\]+(?:\\.*)?$') {
            throw 'OSPOS_BACKUP_COPY_TO must be an absolute Windows path.'
        }
    }
}

# Convert a UTC instant to Beirut time with the same fixed rule as backup-retention.sh.
function Get-BeirutTime {
    param([DateTimeOffset]$Utc)

    $year = $Utc.UtcDateTime.Year
    $marchLast = ([datetime]::new($year, 4, 1)).AddDays(-1)
    while ($marchLast.DayOfWeek -ne [DayOfWeek]::Sunday) { $marchLast = $marchLast.AddDays(-1) }
    $octoberLast = ([datetime]::new($year, 11, 1)).AddDays(-1)
    while ($octoberLast.DayOfWeek -ne [DayOfWeek]::Sunday) { $octoberLast = $octoberLast.AddDays(-1) }
    $startUtc = [DateTimeOffset]::new($marchLast, [TimeSpan]::FromHours(2)).UtcDateTime
    $endUtc = [DateTimeOffset]::new($octoberLast, [TimeSpan]::FromHours(3)).UtcDateTime
    $offset = if ($Utc.UtcDateTime -ge $startUtc -and $Utc.UtcDateTime -lt $endUtc) { 3 } else { 2 }
    return $Utc.ToOffset([TimeSpan]::FromHours($offset))
}

# Return the fixed test epoch when supplied, otherwise use the current UTC time.
function Get-BackupNow {
    if ($env:OSPOS_BACKUP_NOW_EPOCH) {
        if ($env:OSPOS_BACKUP_NOW_EPOCH -notmatch '^[0-9]+$') { throw 'OSPOS_BACKUP_NOW_EPOCH must be a non-negative epoch value.' }
        return [DateTimeOffset]::FromUnixTimeSeconds([long]$env:OSPOS_BACKUP_NOW_EPOCH)
    }
    return [DateTimeOffset]::UtcNow
}

# Append a skipped scheduled run without checking Docker or taking the shop lock.
function Write-SkippedBackupLog {
    param([string]$Reason)

    $timestamp = [DateTime]::UtcNow.ToString('yyyy-MM-ddTHH:mm:ssZ')
    $line = "$timestamp result=skipped archive=- size=- deleted=0 copy=- copy_deleted=0 message=$Reason`n"
    [System.IO.File]::AppendAllText($logFile, $line, [System.Text.UTF8Encoding]::new($false))
}

# Read the rollback archive that must be protected; a damaged record pauses all deletion instead of failing the backup.
function Read-RollbackProtection {
    $rollbackFile = Join-Path $dataDirectory 'rollback.conf'
    if (-not (Test-Path -LiteralPath $rollbackFile)) { return }
    $archiveName = $null
    try {
        $setting = Read-ConfiguredValue -Path $rollbackFile -Key 'ROLLBACK_ARCHIVE' -Required
        $archiveName = $setting.Value
    } catch {
        $archiveName = $null
    }
    if ($archiveName -match '^ospos-backup-[0-9]{8}-[0-9]{6}\.tar\.gz$') {
        $script:rollbackProtect = $archiveName
    } else {
        $script:configuredLegacyKeep = '0'
        Write-Warning 'The rollback record could not be read, so no old backup is deleted this time.'
    }
}

# Append one host-side launcher failure line to the known backup log.
function Write-LauncherFailureLog {
    param([string]$Path, [string]$Reason)

    if ($script:launcherFailureLogged -or [string]::IsNullOrWhiteSpace($Path)) { return }
    $script:launcherFailureLogged = $true
    $message = ($Reason -replace '[^A-Za-z0-9_.:-]+', '_').Trim('_')
    if ($message.Length -gt 120) { $message = $message.Substring(0, 120) }
    if ([string]::IsNullOrWhiteSpace($message)) { $message = 'Launcher_failed' }
    $timestamp = [DateTime]::UtcNow.ToString("yyyy-MM-ddTHH:mm:ssZ")
    $line = "$timestamp result=failed archive=- size=- deleted=0 copy=- copy_deleted=0 message=$message`n"
    $encoding = [System.Text.UTF8Encoding]::new($false)
    try {
        [System.IO.File]::AppendAllText($Path, $line, $encoding)
    } catch {
        Write-Warning "Could not write the backup failure log: $Path"
    }
}

# Lock a client backup, record its owner, and report a held-lock failure.
function Enter-BackupLock {
    if ($null -eq $dataDirectory -or $env:OSPOS_SHOP_LOCK_HELD -eq '1') { return }
    $script:shopLockDirectory = Join-Path $dataDirectory '.shop-command.lock'
    try {
        $temporaryLockDirectory = Join-Path $dataDirectory ('.shop-command.lock.' + [Guid]::NewGuid().ToString('N'))
        [System.IO.Directory]::CreateDirectory($temporaryLockDirectory) | Out-Null
        try {
            # Moving a unique empty directory fails atomically when the lock already exists.
            [System.IO.Directory]::Move($temporaryLockDirectory, $shopLockDirectory)
        } catch {
            Remove-Item -LiteralPath $temporaryLockDirectory -Recurse -Force -ErrorAction SilentlyContinue
            throw
        }
    } catch {
        if ($scheduled) {
            Write-SkippedBackupLog -Reason 'shop_lock_held'
            exit 0
        }
        $ownerPid = if (Test-Path -LiteralPath (Join-Path $shopLockDirectory 'pid')) { Get-Content -LiteralPath (Join-Path $shopLockDirectory 'pid') -Raw } else { 'unknown' }
        $ownerHost = if (Test-Path -LiteralPath (Join-Path $shopLockDirectory 'host')) { Get-Content -LiteralPath (Join-Path $shopLockDirectory 'host') -Raw } else { 'unknown' }
        $ownerCommand = if (Test-Path -LiteralPath (Join-Path $shopLockDirectory 'command')) { Get-Content -LiteralPath (Join-Path $shopLockDirectory 'command') -Raw } else { 'unknown' }
        $startedPath = Join-Path $shopLockDirectory 'started_epoch'
        $age = 'unknown'
        if (Test-Path -LiteralPath $startedPath) {
            $startedEpoch = Get-Content -LiteralPath $startedPath -Raw
            if ($startedEpoch -match '^[0-9]+$') { $age = [Math]::Max(0, [DateTimeOffset]::UtcNow.ToUnixTimeSeconds() - [long]$startedEpoch).ToString() + 's' }
        }
        throw "Shop_lock_held_age_${age}_clear_stale_lock_with_shop_unlock_pid_${ownerPid}_host_${ownerHost}_command_${ownerCommand}"
    }
    $script:shopLockOwned = $true
    $started = [DateTime]::UtcNow.ToString('yyyy-MM-ddTHH:mm:ssZ')
    Set-Content -LiteralPath (Join-Path $shopLockDirectory 'pid') -Value $PID -NoNewline
    Set-Content -LiteralPath (Join-Path $shopLockDirectory 'host') -Value $env:COMPUTERNAME -NoNewline
    Set-Content -LiteralPath (Join-Path $shopLockDirectory 'command') -Value 'backup' -NoNewline
    Set-Content -LiteralPath (Join-Path $shopLockDirectory 'started') -Value $started -NoNewline
    Set-Content -LiteralPath (Join-Path $shopLockDirectory 'started_epoch') -Value ([DateTimeOffset]::UtcNow.ToUnixTimeSeconds()) -NoNewline
}

# Remove the standalone backup lock after the launcher exits.
function Exit-BackupLock {
    if (-not $shopLockOwned) { return }
    Remove-Item -LiteralPath (Join-Path $shopLockDirectory 'pid') -Force -ErrorAction SilentlyContinue
    Remove-Item -LiteralPath (Join-Path $shopLockDirectory 'host') -Force -ErrorAction SilentlyContinue
    Remove-Item -LiteralPath (Join-Path $shopLockDirectory 'command') -Force -ErrorAction SilentlyContinue
    Remove-Item -LiteralPath (Join-Path $shopLockDirectory 'started') -Force -ErrorAction SilentlyContinue
    Remove-Item -LiteralPath (Join-Path $shopLockDirectory 'started_epoch') -Force -ErrorAction SilentlyContinue
    Remove-Item -LiteralPath $shopLockDirectory -Force -ErrorAction SilentlyContinue
    $script:shopLockOwned = $false
}

# Refuse backups while a restore or rollback may have left the database partial.
function Assert-BackupDatabaseSafe {
    if ($null -eq $dataDirectory) { return }
    if (Test-Path -LiteralPath (Join-Path $dataDirectory 'restore.unfinished')) {
        throw 'A restore is unfinished; backup and retention were not run because the database may be partial.'
    }
    if (Test-Path -LiteralPath (Join-Path $dataDirectory 'rollback.unfinished')) {
        throw 'A rollback is unfinished; backup and retention were not run because the database may be partial.'
    }
}

# Check Docker and wait in ten-second steps when a wait limit was given.
function Test-DockerAvailable {
    param([int]$WaitSeconds)

    $elapsed = 0
    while ($true) {
        try {
            & docker info *> $null
            if ($LASTEXITCODE -eq 0) { return $true }
        } catch {
            $null = $_
        }
        if ($elapsed -ge $WaitSeconds) { return $false }
        $pauseSeconds = [Math]::Min(10, $WaitSeconds - $elapsed)
        Start-Sleep -Seconds $pauseSeconds
        $elapsed += $pauseSeconds
    }
}

for ($index = 0; $index -lt $args.Count; $index++) {
    switch ($args[$index]) {
        '--help' {
            & docker run --rm --network $network `
                --mount "type=bind,source=$repoRoot,target=/work,readonly" `
                --entrypoint bash mariadb:10.5 /work/scripts/container/backup.sh --help --db-host $dbHost
            exit $LASTEXITCODE
        }
        '-h' {
            & docker run --rm --network $network `
                --mount "type=bind,source=$repoRoot,target=/work,readonly" `
                --entrypoint bash mariadb:10.5 /work/scripts/container/backup.sh --help --db-host $dbHost
            exit $LASTEXITCODE
        }
        '--destination' {
            if ($index + 1 -ge $args.Count) { throw '--destination needs a directory.' }
            if ($destinationSet) { throw '--destination was given more than once.' }
            $destinationArg = $args[++$index]
            $destinationSet = $true
        }
        '--uploads' {
            if ($index + 1 -ge $args.Count) { throw '--uploads needs a directory.' }
            if ($uploadsSet) { throw '--uploads was given more than once.' }
            $uploadsArg = $args[++$index]
            $uploadsSet = $true
        }
        '--env' {
            if ($index + 1 -ge $args.Count) { throw '--env needs a file path.' }
            if ($envSet) { throw '--env was given more than once.' }
            $envArg = $args[++$index]
            $envSet = $true
        }
        '--data-directory' {
            if ($index + 1 -ge $args.Count) { throw '--data-directory needs a directory.' }
            if ($dataDirectorySet) { throw '--data-directory was given more than once.' }
            $dataDirectoryArg = $args[++$index]
            $dataDirectorySet = $true
        }
        '--network' {
            if ($index + 1 -ge $args.Count) { throw '--network needs a name.' }
            if ($networkSet) { throw '--network was given more than once.' }
            $networkArg = $args[++$index]
            if ([string]::IsNullOrWhiteSpace($networkArg)) { throw '--network needs a name.' }
            $networkSet = $true
        }
        '--wait-for-docker' {
            if ($index + 1 -ge $args.Count) { throw '--wait-for-docker needs a non-negative number of seconds.' }
            if ($waitForDockerSet) { throw '--wait-for-docker was given more than once.' }
            $waitValue = [string]$args[++$index]
            if ($waitValue -notmatch '^[0-9]+$' -or $null -eq ($waitValue -as [int])) { throw '--wait-for-docker needs a non-negative number of seconds.' }
            $waitForDocker = [int]$waitValue
            $waitForDockerSet = $true
        }
        '--scheduled' {
            if ($scheduled) { throw '--scheduled was given more than once.' }
            $scheduled = $true
        }
        '--kind' {
            if ($index + 1 -ge $args.Count) { throw '--kind needs manual, update, or handover.' }
            if ($null -ne $kindArg) { throw '--kind was given more than once.' }
            $kindArg = [string]$args[++$index]
            if ($kindArg -notin @('manual', 'update', 'handover')) { throw '--kind needs manual, update, or handover.' }
        }
        default { throw "Unknown option: $($args[$index])" }
    }
}

if ($dataDirectorySet) { $dataDirectory = $dataDirectoryArg }
if ($networkSet) { $network = $networkArg }
if ($null -ne $dataDirectory) {
    if (-not (Test-Path -LiteralPath $dataDirectory -PathType Container)) { throw "Client data directory does not exist: $dataDirectory" }
    $dataDirectory = (Resolve-Path -LiteralPath $dataDirectory).Path
    if ($null -eq $uploadsArg) { $uploadsArg = Join-Path $dataDirectory 'uploads' }
    if ($null -eq $envArg) { $envArg = Join-Path $dataDirectory 'secrets\app.env' }
    $configArg = Join-Path $dataDirectory 'ospos.conf'
} else {
    if (-not $destinationSet) { throw '--destination is required unless OSPOS_DATA_DIR is set.' }
    if ($null -eq $uploadsArg) { $uploadsArg = Join-Path $repoRoot 'public\uploads' }
    if ($null -eq $envArg) { $envArg = Join-Path $repoRoot '.env' }
}
if (-not $destinationSet -and $null -eq $dataDirectory) { throw '--destination is required unless OSPOS_DATA_DIR is set.' }
if ($null -ne $dataDirectory) {
    # Until ospos.conf is read, log config errors to the default client backups folder when it exists.
    $defaultBackups = Join-Path $dataDirectory 'backups'
    if (Test-Path -LiteralPath $defaultBackups -PathType Container) { $logFile = Join-Path $defaultBackups 'backup.log' }
    try {
        if (-not (Test-Path -LiteralPath $configArg -PathType Leaf)) { throw "Config file does not exist: $configArg" }
        Read-ClientBackupDestination
        if (-not (Test-Path -LiteralPath $configDestination -PathType Container)) { throw "Configured backup destination does not exist: $configDestination" }
    } catch {
        Write-LauncherFailureLog -Path $logFile -Reason $_.Exception.Message
        throw
    }
    $configDestination = (Resolve-Path -LiteralPath $configDestination).Path
    $destination = $configDestination
    $logFile = Join-Path $configDestination 'backup.log'
} else {
    if (-not (Test-Path -LiteralPath $destinationArg -PathType Container)) { throw "Destination directory does not exist: $destinationArg" }
    $destination = (Resolve-Path -LiteralPath $destinationArg).Path
    $logFile = Join-Path $destination 'backup.log'
}

try {
    if ($null -ne $dataDirectory) {
        Read-ClientBackupOptions
        Read-RollbackProtection
    }
    if ($scheduled) {
        $beirutNow = Get-BeirutTime -Utc (Get-BackupNow)
        $insideHours = if ($configuredFirstHour -le $configuredLastHour) {
            $beirutNow.Hour -ge $configuredFirstHour -and $beirutNow.Hour -le $configuredLastHour
        } else {
            $beirutNow.Hour -ge $configuredFirstHour -or $beirutNow.Hour -le $configuredLastHour
        }
        if (-not $insideHours) {
            Write-SkippedBackupLog -Reason 'outside_opening_hours'
            exit 0
        }
        $lockDirectory = if ($null -ne $dataDirectory) { Join-Path $dataDirectory '.shop-command.lock' } else { $null }
        if ($env:OSPOS_SHOP_LOCK_HELD -eq '1' -or ($lockDirectory -and (Test-Path -LiteralPath $lockDirectory))) {
            Write-SkippedBackupLog -Reason 'shop_lock_held'
            exit 0
        }
    }
    Enter-BackupLock
    Assert-BackupDatabaseSafe
    if ($destinationSet) {
        if (-not (Test-Path -LiteralPath $destinationArg -PathType Container)) { throw "Destination directory does not exist: $destinationArg" }
        $destination = (Resolve-Path -LiteralPath $destinationArg).Path
    }
    if (-not [System.IO.Path]::IsPathRooted($uploadsArg)) { $uploadsArg = Join-Path $repoRoot $uploadsArg }
    if (-not (Test-Path -LiteralPath $uploadsArg -PathType Container)) { throw "Uploads directory does not exist: $uploadsArg" }
    if (-not (Test-Path -LiteralPath $envArg -PathType Leaf)) { throw "Environment file does not exist: $envArg" }
    $uploads = (Resolve-Path -LiteralPath $uploadsArg).Path
    $uploadsParent = [System.IO.Path]::GetDirectoryName($uploads)
    $uploadsName = [System.IO.Path]::GetFileName($uploads)
    $envFile = (Resolve-Path -LiteralPath $envArg).Path

    $dockerArgs = @(
        'run', '--rm', '--network', $network,
        '--mount', "type=bind,source=$repoRoot,target=/work,readonly",
        '--mount', "type=bind,source=$uploadsParent,target=/uploads-parent,readonly",
        '--mount', "type=bind,source=$envFile,target=/client.env,readonly"
    )
    if ($scheduled) { $dockerArgs += @('--cpu-shares', '256') }
    if ($destinationSet) { $dockerArgs += @('--mount', "type=bind,source=$destination,target=/destination") }
    if ($null -ne $dataDirectory -and -not $destinationSet) {
        $dockerArgs += @(
            '--mount', "type=bind,source=$configArg,target=/client/ospos.conf,readonly",
            '--mount', "type=bind,source=$configDestination,target=/client/$configDestinationName"
        )
    }
    if ($null -ne $dataDirectory -and $destinationSet) {
        $dockerArgs += @('--mount', "type=bind,source=$configDestination,target=/log-destination")
    }
    if ($null -ne $dataDirectory -and $configuredCopyTo -and (Test-Path -LiteralPath $configuredCopyTo -PathType Container)) {
        $copyDirectory = (Resolve-Path -LiteralPath $configuredCopyTo).Path
        $dockerArgs += @('--mount', "type=bind,source=$copyDirectory,target=/copy")
    }
    $dockerArgs += @('--entrypoint', 'bash', 'mariadb:10.5', '/work/scripts/container/backup.sh')
    if ($destinationSet) {
        $dockerArgs += @('--destination', '/destination')
        if ($null -ne $dataDirectory) { $dockerArgs += @('--log', '/log-destination/backup.log') }
    } else {
        $dockerArgs += @('--config', '/client/ospos.conf')
    }
    $dockerArgs += @('--uploads', "/uploads-parent/$uploadsName", '--env', '/client.env', '--db-host', $dbHost)
    if ($null -ne $dataDirectory) {
        $dockerArgs += @(
            '--keep-hourly', $configuredKeepHourly,
            '--keep-daily', $configuredKeepDaily,
            '--keep-weekly', $configuredKeepWeekly,
            '--keep-monthly', $configuredKeepMonthly,
            '--manual-days', $configuredManualDays,
            '--legacy-keep', $configuredLegacyKeep,
            '--first-hour', $configuredFirstHour,
            '--last-hour', $configuredLastHour
        )
        if ($configuredCopyTo) {
            if ($null -ne $copyDirectory) {
                $dockerArgs += @('--copy-to', '/copy')
            } else {
                $dockerArgs += @('--copy-missing', $configuredCopyTo)
            }
        }
    }
    if ($null -ne $kindArg) { $dockerArgs += @('--kind', $kindArg) }
    if ($null -ne $rollbackProtect) { $dockerArgs += @('--protect', $rollbackProtect) }

    if (-not (Test-DockerAvailable -WaitSeconds $waitForDocker)) { throw 'Docker_is_not_running' }

    # Rewrite mounted container paths while keeping Docker's exit status.
    & docker @dockerArgs | ForEach-Object {
        $line = [string]$_
        if ($line.StartsWith('/destination/')) {
            Write-Output (Join-Path -Path $destination -ChildPath $line.Substring('/destination/'.Length))
        } elseif ($line.StartsWith('/copy/')) {
            Write-Output (Join-Path -Path $copyDirectory -ChildPath $line.Substring('/copy/'.Length))
        } elseif ($line.StartsWith('/client/') -and $null -ne $dataDirectory) {
            Write-Output (Join-Path -Path $dataDirectory -ChildPath $line.Substring('/client/'.Length))
        } else {
            Write-Output $_
        }
    }
    $dockerExitCode = $LASTEXITCODE
    if ($dockerExitCode -ne 0 -and $dockerExitCode -ne 1) {
        Write-LauncherFailureLog -Path $logFile -Reason "Backup_container_failed_exit_$dockerExitCode"
    }
    exit $dockerExitCode
} catch {
    Write-LauncherFailureLog -Path $logFile -Reason $_.Exception.Message
    throw
} finally {
    Exit-BackupLock
}
