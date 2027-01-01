$ErrorActionPreference = 'Stop'

$suffix = [Guid]::NewGuid().ToString('N').Substring(0, 8)
$taskCloseName = "OSPOS close shop test $suffix"
$taskOpenName = "OSPOS open shop test $suffix"
# TEMP can be a short 8.3 path, and the task stores the long one.
$testRoot = Join-Path ([Environment]::GetFolderPath('LocalApplicationData')) "Temp\ospos-shop-tasks-test-$suffix"
$repoCopy = Join-Path $testRoot 'repo'
$scriptCopy = Join-Path $repoCopy 'scripts'
$clientParent = Join-Path $testRoot 'client-parent'
$clientDirectory = Join-Path $clientParent 'client'
$progressDirectory = Join-Path $testRoot 'progress'
$shopLog = Join-Path $testRoot 'shop-calls.log'
$probeErrorFile = Join-Path $testRoot 'probe-error.txt'
$probeScript = Join-Path $testRoot 'user-probe.ps1'
$shopTaskScript = Join-Path $scriptCopy 'shop-task.ps1'
$shopTasksScript = Join-Path $scriptCopy 'shop-tasks.ps1'
$createdUser = $null
$userPassword = $null
$userCredential = $null
$userSid = $null
$registered = $false
$noInteractiveSession = $false
$scriptFailure = $null
$environmentNames = @('OSPOS_CLOSE_TASK_NAME', 'OSPOS_OPEN_TASK_NAME', 'OSPOS_PROGRESS_DIR', 'OSPOS_DATA_DIR')
$oldEnvironment = @{}
foreach ($name in $environmentNames) { $oldEnvironment[$name] = [Environment]::GetEnvironmentVariable($name, 'Process') }

# Set a test folder to the exact safe permissions used for the copied task code.
function Set-TestFolderAccess {
    param([string]$Path, [string]$ShopSid, [string]$SystemSid, [string]$AdministratorsSid, [string]$UsersSid)

    $acl = Get-Acl -LiteralPath $Path
    $acl.SetAccessRuleProtection($true, $false)
    foreach ($rule in @($acl.Access)) { $null = $acl.RemoveAccessRuleSpecific($rule) }
    $inheritance = [System.Security.AccessControl.InheritanceFlags]::ContainerInherit -bor
        [System.Security.AccessControl.InheritanceFlags]::ObjectInherit
    foreach ($sid in @($SystemSid, $AdministratorsSid, $ShopSid)) {
        $rule = [System.Security.AccessControl.FileSystemAccessRule]::new(
            ([System.Security.Principal.SecurityIdentifier]::new($sid)),
            [System.Security.AccessControl.FileSystemRights]::FullControl, $inheritance,
            [System.Security.AccessControl.PropagationFlags]::None,
            [System.Security.AccessControl.AccessControlType]::Allow)
        $acl.AddAccessRule($rule)
    }
    $usersRule = [System.Security.AccessControl.FileSystemAccessRule]::new(
        ([System.Security.Principal.SecurityIdentifier]::new($UsersSid)),
        [System.Security.AccessControl.FileSystemRights]::ReadAndExecute, $inheritance,
        [System.Security.AccessControl.PropagationFlags]::None,
        [System.Security.AccessControl.AccessControlType]::Allow)
    $acl.AddAccessRule($usersRule)
    Set-Acl -LiteralPath $Path -AclObject $acl
}

# Add a Users modify rule to one test path.
function Add-TestUsersModify {
    param([string]$Path, [string]$UsersSid)

    $acl = Get-Acl -LiteralPath $Path
    $rule = [System.Security.AccessControl.FileSystemAccessRule]::new(
        ([System.Security.Principal.SecurityIdentifier]::new($UsersSid)),
        [System.Security.AccessControl.FileSystemRights]::Modify,
        [System.Security.AccessControl.AccessControlType]::Allow)
    $acl.AddAccessRule($rule)
    Set-Acl -LiteralPath $Path -AclObject $acl
}

# Run the shop task installer in an isolated Windows PowerShell process.
function Invoke-ShopTaskInstaller {
    param([string[]]$Arguments)

    $savedErrorActionPreference = $ErrorActionPreference
    try {
        $ErrorActionPreference = 'Continue'
        $installerOutput = & (Join-Path $PSHOME 'powershell.exe') -NoProfile -NonInteractive -ExecutionPolicy Bypass -File $shopTasksScript @Arguments 2>&1
        $installerExitCode = $LASTEXITCODE
        foreach ($line in @($installerOutput)) { Write-Host "  installer: $line" }
        return $installerExitCode
    } finally {
        $ErrorActionPreference = $savedErrorActionPreference
    }
}

# Quote one value for a native Windows command line using the PowerShell 5.1 process API.
function ConvertTo-WindowsProcessArgument {
    param([string]$Value)

    $builder = New-Object System.Text.StringBuilder
    [void]$builder.Append('"')
    $backslashes = 0
    foreach ($character in $Value.ToCharArray()) {
        if ($character -eq [char]'\') { $backslashes++; continue }
        if ($character -eq [char]'"') {
            if ($backslashes -gt 0) { [void]$builder.Append(('\' * ($backslashes * 2))) }
            [void]$builder.Append('\"')
            $backslashes = 0
            continue
        }
        if ($backslashes -gt 0) { [void]$builder.Append(('\' * $backslashes)); $backslashes = 0 }
        [void]$builder.Append($character)
    }
    if ($backslashes -gt 0) { [void]$builder.Append(('\' * ($backslashes * 2))) }
    [void]$builder.Append('"')
    return $builder.ToString()
}

# Choose the same Git Bash executable as shop-task.ps1.
function Get-ShopTaskBashPath {
    foreach ($registryPath in @('HKLM:\SOFTWARE\GitForWindows', 'HKCU:\SOFTWARE\GitForWindows')) {
        try {
            $installPath = (Get-ItemProperty -LiteralPath $registryPath -Name InstallPath -ErrorAction Stop).InstallPath
            if ($installPath) {
                $candidate = Join-Path $installPath 'bin\bash.exe'
                if (Test-Path -LiteralPath $candidate -PathType Leaf) { return $candidate }
            }
        } catch {
        }
    }
    $candidate = 'C:\Program Files\Git\bin\bash.exe'
    if (Test-Path -LiteralPath $candidate -PathType Leaf) { return $candidate }
    return $null
}

# Run one permission probe as the temporary standard account.
function Invoke-StandardProbe {
    param([string]$Operation, [string]$TaskName, [string]$ProgressFile, [string]$Folder)

    $parts = @('-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', (ConvertTo-WindowsProcessArgument $probeScript))
    [System.IO.File]::WriteAllText($probeErrorFile, '', [System.Text.Encoding]::ASCII)
    foreach ($value in @($Operation, $TaskName, $ProgressFile, $Folder, $userSid, $probeErrorFile)) {
        $parts += (ConvertTo-WindowsProcessArgument $value)
    }
    $process = Start-Process -FilePath (Join-Path $PSHOME 'powershell.exe') -Credential $userCredential `
        -ArgumentList ($parts -join ' ') -Wait -PassThru -WindowStyle Hidden -WorkingDirectory $env:SystemRoot
    if ($process.ExitCode -eq 4 -and (Test-Path -LiteralPath $probeErrorFile)) {
        Write-Host "  probe: $([System.IO.File]::ReadAllText($probeErrorFile))"
    }
    return $process.ExitCode
}

# Poll a registered task until its fake shop action writes the requested target.
function Wait-ForShopCall {
    param([string]$ExpectedCall, [string]$TaskName)

    for ($attempt = 0; $attempt -lt 15; $attempt++) {
        if (Test-Path -LiteralPath $shopLog) {
            $lines = @(Get-Content -LiteralPath $shopLog)
            if ($lines -contains $ExpectedCall) { return $true }
        }
        Start-Sleep -Seconds 1
    }
    $taskInfo = Get-ScheduledTaskInfo -TaskName $TaskName -ErrorAction Stop
    $resultCode = [int64]$taskInfo.LastTaskResult
    if ($resultCode -eq 2147943712 -or $resultCode -eq 2147750688) { return $false }
    throw "Task '$TaskName' did not call the fake shop; last result was $resultCode."
}

# Start a task as the shop account and identify a missing interactive session.
function Start-ShopTaskForTest {
    param([string]$TaskName, [string]$ExpectedCall)

    try {
        Start-ScheduledTask -TaskName $TaskName -ErrorAction Stop
    } catch {
        $resultCode = '{0:X8}' -f $_.Exception.HResult
        if ($resultCode -in @('80070520', '80041320')) { return $false }
        throw
    }
    return Wait-ForShopCall -ExpectedCall $ExpectedCall -TaskName $TaskName
}

# Remove the two uniquely named test tasks if either remains.
function Remove-TestShopTasks {
    foreach ($taskName in @($taskCloseName, $taskOpenName)) {
        try { Unregister-ScheduledTask -TaskName $taskName -Confirm:$false -ErrorAction Stop } catch { }
    }
}

# List the scheduler before confirming that a refused registration left no test task behind.
function Assert-NoTemporaryShopTasks {
    $allTasks = @(Get-ScheduledTask -ErrorAction Stop)
    foreach ($task in $allTasks) {
        if ($task.TaskName -ceq $taskCloseName -or $task.TaskName -ceq $taskOpenName) {
            throw "Refused registration left temporary task '$($task.TaskName)' registered."
        }
    }
}

try {
    $currentIdentity = [System.Security.Principal.WindowsIdentity]::GetCurrent()
    $shopSid = $currentIdentity.User.Value
    $shopAccount = $currentIdentity.Name
    $systemSid = 'S-1-5-18'
    $administratorsSid = 'S-1-5-32-544'
    $usersSid = 'S-1-5-32-545'
    $repoRoot = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
    $sourceScripts = Join-Path $repoRoot 'scripts'

    $bashPath = Get-ShopTaskBashPath
    if (-not $bashPath) { throw 'Git Bash was not found at the paths used by shop-task.ps1.' }
    $bashStatusOutput = & $bashPath -c 'shutdown.exe -a >/dev/null 2>&1; echo $?'
    $bashStatus = (@($bashStatusOutput) -join "`n").Trim()
    Write-Output "Git Bash saw shutdown.exe -a exit code: $bashStatus"
    if ($bashStatus -ne '92') { throw "Git Bash reported $bashStatus for shutdown.exe -a with no shutdown pending; expected 92." }

    $passwordText = 'OSpos-' + [Guid]::NewGuid().ToString('N') + 'aA1!'
    $userPassword = ConvertTo-SecureString $passwordText -AsPlainText -Force
    $createdUser = 'ospostest' + $suffix
    $localUser = New-LocalUser -Name $createdUser -Password $userPassword -PasswordNeverExpires -UserMayNotChangePassword
    $userSid = $localUser.SID.Value
    $userCredential = [System.Management.Automation.PSCredential]::new("$env:COMPUTERNAME\$createdUser", $userPassword)

    $null = New-Item -ItemType Directory -Path $testRoot -Force
    Set-TestFolderAccess -Path $testRoot -ShopSid $shopSid -SystemSid $systemSid -AdministratorsSid $administratorsSid -UsersSid $usersSid
    $null = New-Item -ItemType Directory -Path (Join-Path $clientDirectory 'secrets') -Force
    Set-TestFolderAccess -Path $clientDirectory -ShopSid $shopSid -SystemSid $systemSid -AdministratorsSid $administratorsSid -UsersSid $usersSid
    # Like C:\OSPOS on a normal PC, where signed-in users can change the folder above the client folder.
    Add-TestUsersModify -Path $clientParent -UsersSid $usersSid
    [System.IO.File]::WriteAllText((Join-Path $clientParent 'old-backup.txt'), 'backup', [System.Text.Encoding]::ASCII)
    $null = New-Item -ItemType Directory -Path $scriptCopy -Force
    $null = New-Item -ItemType Directory -Path (Join-Path $scriptCopy 'container') -Force
    $null = New-Item -ItemType Directory -Path (Join-Path $repoCopy 'docker') -Force
    Copy-Item -LiteralPath (Join-Path $sourceScripts 'shop-task.ps1') -Destination $scriptCopy
    Copy-Item -LiteralPath (Join-Path $sourceScripts 'shop-tasks.ps1') -Destination $scriptCopy
    [System.IO.File]::WriteAllText((Join-Path $repoCopy 'docker-compose.yml'), "services:`n  ospos: {}`n", [System.Text.Encoding]::ASCII)
    [System.IO.File]::WriteAllText((Join-Path $repoCopy 'docker-compose.dev.yml'), "services:`n  ospos: {}`n", [System.Text.Encoding]::ASCII)
    [System.IO.File]::WriteAllText((Join-Path $clientDirectory 'ospos.conf'), "OSPOS_HTTP_PORT=18080`n", [System.Text.Encoding]::ASCII)
    [System.IO.File]::WriteAllText((Join-Path $scriptCopy 'container\task-test.sh'), "#!/usr/bin/env bash`nexit 0`n", [System.Text.Encoding]::ASCII)
    [System.IO.File]::WriteAllText((Join-Path (Join-Path $repoCopy 'docker') 'task-test.txt'), 'task test', [System.Text.Encoding]::ASCII)
    [System.IO.File]::WriteAllText($probeErrorFile, '', [System.Text.Encoding]::ASCII)
    $probeErrorAcl = Get-Acl -LiteralPath $probeErrorFile
    $probeErrorRule = [System.Security.AccessControl.FileSystemAccessRule]::new(
        ([System.Security.Principal.SecurityIdentifier]::new($userSid)),
        [System.Security.AccessControl.FileSystemRights]::FullControl,
        [System.Security.AccessControl.AccessControlType]::Allow)
    $probeErrorAcl.AddAccessRule($probeErrorRule)
    Set-Acl -LiteralPath $probeErrorFile -AclObject $probeErrorAcl

    $logPathForBash = $shopLog.Replace('\', '/')
    $logPathForBash = $logPathForBash.Replace("'", "'\''")
    $fakeShopTemplate = @'
#!/usr/bin/env bash
set -euo pipefail
printf '%s\n' "$@" >> '__LOG_PATH__'
'@
    $fakeShop = $fakeShopTemplate.Replace('__LOG_PATH__', $logPathForBash)
    $fakeShop = $fakeShop -replace "`r`n?", "`n"
    [System.IO.File]::WriteAllText((Join-Path $repoCopy 'shop'), $fakeShop, [System.Text.Encoding]::ASCII)
    $null = New-Item -ItemType Directory -Path $progressDirectory -Force
    Set-TestFolderAccess -Path $progressDirectory -ShopSid $shopSid -SystemSid $systemSid -AdministratorsSid $administratorsSid -UsersSid $usersSid
    $oldProgressFile = Join-Path $progressDirectory 'shop-progress.json'
    [System.IO.File]::WriteAllText($oldProgressFile, '{"state":"open","time":1798770000}', [System.Text.Encoding]::ASCII)
    $oldProgressAcl = Get-Acl -LiteralPath $oldProgressFile
    $oldProgressUsersRule = [System.Security.AccessControl.FileSystemAccessRule]::new(
        ([System.Security.Principal.SecurityIdentifier]::new($usersSid)),
        [System.Security.AccessControl.FileSystemRights]::Modify,
        [System.Security.AccessControl.AccessControlType]::Allow)
    $oldProgressAcl.AddAccessRule($oldProgressUsersRule)
    Set-Acl -LiteralPath $oldProgressFile -AclObject $oldProgressAcl

$userProbe = @'
param([string]$Operation, [string]$TaskName, [string]$ProgressFile, [string]$Folder, [string]$ExpectedSid, [string]$ErrorFile)
$ErrorActionPreference = 'Stop'
if ([System.Security.Principal.WindowsIdentity]::GetCurrent().User.Value -ne $ExpectedSid) { exit 3 }
try {
    switch ($Operation) {
        'start' { Start-ScheduledTask -TaskName $TaskName -ErrorAction Stop; exit 0 }
        'schtasks-query' {
            & (Join-Path $env:SystemRoot 'System32\schtasks.exe') /query /tn $TaskName *> $null
            if ($LASTEXITCODE -eq 0) { exit 0 }
            exit 1
        }
        'schtasks-run' {
            & (Join-Path $env:SystemRoot 'System32\schtasks.exe') /run /tn $TaskName *> $null
            if ($LASTEXITCODE -eq 0) { exit 0 }
            exit 1
        }
        'change' {
            $task = Get-ScheduledTask -TaskName $TaskName -ErrorAction Stop
            $task.Settings.Enabled = $false
            Set-ScheduledTask -InputObject $task -ErrorAction Stop | Out-Null
            exit 0
        }
        'disable' { Disable-ScheduledTask -TaskName $TaskName -ErrorAction Stop | Out-Null; exit 0 }
        'delete' { Unregister-ScheduledTask -TaskName $TaskName -Confirm:$false -ErrorAction Stop; exit 0 }
        'read' { $null = [System.IO.File]::ReadAllText($ProgressFile); exit 0 }
        'write' { [System.IO.File]::AppendAllText($ProgressFile, 'x'); exit 0 }
        'delete-progress' { Remove-Item -LiteralPath $ProgressFile -Force -ErrorAction Stop; exit 0 }
        'create-progress' { [System.IO.File]::WriteAllText((Join-Path $Folder 'staff-created.txt'), 'x'); exit 0 }
    }
    exit 2
} catch {
    $accessDenied = $false
    $exception = $_.Exception
    while ($null -ne $exception) {
        $exceptionCode = '{0:X8}' -f $exception.HResult
        if ($exception -is [System.UnauthorizedAccessException] -or $exceptionCode -in @('80070005', '80041003')) {
            $accessDenied = $true
        }
        if ($exception -is [Microsoft.Management.Infrastructure.CimException]) {
            try {
                if ([string]$exception.NativeErrorCode -eq 'AccessDenied') { $accessDenied = $true }
            } catch {
            }
        }
        $exception = $exception.InnerException
    }
    if ($_.CategoryInfo.Category -eq 'PermissionDenied' -or $_.FullyQualifiedErrorId -match '0x80070005') { $accessDenied = $true }
    if ($accessDenied) { exit 1 }
    [System.IO.File]::WriteAllText($ErrorFile, "$($_.Exception.Message) $($_.FullyQualifiedErrorId) $($_.CategoryInfo.Category)", [System.Text.Encoding]::UTF8)
    exit 4
}
'@
    Set-Content -LiteralPath $probeScript -Value $userProbe -Encoding ASCII

    $env:OSPOS_CLOSE_TASK_NAME = $taskCloseName
    $env:OSPOS_OPEN_TASK_NAME = $taskOpenName
    $env:OSPOS_PROGRESS_DIR = $progressDirectory
    $env:OSPOS_DATA_DIR = $clientDirectory

    $parentAclBefore = Get-Acl -LiteralPath $testRoot
    Add-TestUsersModify -Path $testRoot -UsersSid $usersSid
    try {
        $refusedExit = Invoke-ShopTaskInstaller -Arguments @()
    } finally {
        Set-Acl -LiteralPath $testRoot -AclObject $parentAclBefore
    }
    if ($refusedExit -eq 0) { throw 'shop-tasks.ps1 accepted a repo under a parent folder staff can modify.' }
    Assert-NoTemporaryShopTasks

    $clientConfig = Join-Path $clientDirectory 'ospos.conf'
    $clientConfigAclBefore = Get-Acl -LiteralPath $clientConfig
    Add-TestUsersModify -Path $clientConfig -UsersSid $usersSid
    try {
        $refusedExit = Invoke-ShopTaskInstaller -Arguments @()
    } finally {
        Set-Acl -LiteralPath $clientConfig -AclObject $clientConfigAclBefore
    }
    if ($refusedExit -eq 0) { throw 'shop-tasks.ps1 accepted a staff-writable client ospos.conf.' }
    Assert-NoTemporaryShopTasks

    $env:OSPOS_DATA_DIR = ''
    $refusedExit = Invoke-ShopTaskInstaller -Arguments @()
    if ($refusedExit -eq 0) { throw 'shop-tasks.ps1 accepted a missing OSPOS_DATA_DIR.' }
    Assert-NoTemporaryShopTasks
    $env:OSPOS_DATA_DIR = $clientDirectory

    $installExit = Invoke-ShopTaskInstaller -Arguments @()
    if ($installExit -ne 0) { throw "shop-tasks.ps1 registration failed with exit code $installExit." }
    $registered = $true
    if (Test-Path -LiteralPath $oldProgressFile) { throw 'Registration kept the old shop-progress.json with its own access rules.' }
    [System.IO.File]::WriteAllText($oldProgressFile, '{"state":"open","time":1798770000}', [System.Text.Encoding]::ASCII)

    . $shopTasksScript
    $closeTask = Get-ScheduledTask -TaskName $taskCloseName -ErrorAction Stop
    $openTask = Get-ScheduledTask -TaskName $taskOpenName -ErrorAction Stop
    foreach ($task in @($closeTask, $openTask)) {
        $mode = if ($task.TaskName -eq $taskCloseName) { 'close' } else { 'open' }
        if ((Get-AccountSid $task.Principal.UserId) -ne $shopSid) { throw "Task '$($task.TaskName)' runs under the wrong account." }
        $taskScriptPath = Join-Path $repoCopy 'scripts\shop-task.ps1'
        $expectedArguments = '-NoProfile -NonInteractive -ExecutionPolicy Bypass -WindowStyle Hidden -File "' + $taskScriptPath + '" ' + $mode
        if ($task.Actions.Count -ne 1 -or $task.Actions[0].Execute -ne 'powershell.exe' -or
            $task.Actions[0].Arguments -ne $expectedArguments -or $task.Actions[0].WorkingDirectory -ne $repoCopy) {
            throw "Task '$($task.TaskName)' has the wrong action: $($task.Actions[0].Execute) $($task.Actions[0].Arguments) in $($task.Actions[0].WorkingDirectory)"
        }
        if ($task.Triggers.Count -ne 0) { throw "Task '$($task.TaskName)' has a trigger." }
        if ([string]$task.Settings.MultipleInstances -notin @('IgnoreNew', '2')) { throw "Task '$($task.TaskName)' does not ignore new instances." }
        if ([string]$task.Settings.ExecutionTimeLimit -notin @('PT20M', '00:20:00')) { throw "Task '$($task.TaskName)' has the wrong limit." }
        if ($task.Settings.DisallowStartIfOnBatteries -or $task.Settings.StopIfGoingOnBatteries) { throw "Task '$($task.TaskName)' is restricted on batteries." }
        if (-not $task.Settings.AllowDemandStart) { throw "Task '$($task.TaskName)' does not allow demand starts." }
        if ([string]$task.Principal.LogonType -notin @('Interactive', '3') -or
            [string]$task.Principal.RunLevel -notin @('Limited', '0')) { throw "Task '$($task.TaskName)' has the wrong principal settings." }
    }
    Assert-StaffReadOnlyAccess -Path $clientParent -ShopSid $shopSid -SystemSid $systemSid `
        -AdministratorsSid $administratorsSid -UsersSid $usersSid -IncludeContents $false
    $usersOnBackup = @((Get-Acl -LiteralPath (Join-Path $clientParent 'old-backup.txt')).GetAccessRules($true, $true, [System.Security.Principal.SecurityIdentifier]) | Where-Object { $_.IdentityReference.Value -eq $usersSid })
    if ($usersOnBackup.Count -ne 0) { throw 'Staff can read a file that takes its access from the folder above the client folder.' }
    Assert-StaffReadOnlyAccess -Path $progressDirectory -ShopSid $shopSid -SystemSid $systemSid `
        -AdministratorsSid $administratorsSid -UsersSid $usersSid -IncludeContents $true
    $wrongRightRejected = $false
    $wrongSddl = "D:P(A;;FA;;;SY)(A;;FA;;;BA)(A;;FA;;;$shopSid)(A;;FA;;;IU)"
    try { Assert-TaskSecurityDescriptor -Sddl $wrongSddl -ShopSid $shopSid } catch { $wrongRightRejected = $true }
    if (-not $wrongRightRejected) { throw 'The task ACL check accepted full access for Interactive Users.' }

    $taskLog = Join-Path $testRoot 'task-shop-calls.log'
    $logPathForBash = $taskLog.Replace('\', '/').Replace("'", "'\''")
    $fakeShop = $fakeShop.Replace($shopLog.Replace('\', '/').Replace("'", "'\''"), $logPathForBash)
    $fakeShop = $fakeShop -replace "`r`n?", "`n"
    [System.IO.File]::WriteAllText((Join-Path $repoCopy 'shop'), $fakeShop, [System.Text.Encoding]::ASCII)
    $shopLog = $taskLog
    Set-Content -LiteralPath $shopLog -Value '' -Encoding ASCII

    $ran = Start-ShopTaskForTest -ExpectedCall 'run-request' -TaskName $taskCloseName
    if (-not $ran) {
        $noInteractiveSession = $true
    } else {
        $ran = Start-ShopTaskForTest -ExpectedCall 'open-request' -TaskName $taskOpenName
        if (-not $ran) { $noInteractiveSession = $true }
    }
    if ($noInteractiveSession) {
        Write-Output 'NOT TESTED: no interactive session'
    } else {
        Write-Output 'The registered tasks ran their expected fake shop targets.'
    }

    Set-Content -LiteralPath $shopLog -Value '' -Encoding ASCII
    & (Join-Path $PSHOME 'powershell.exe') -NoProfile -NonInteractive -ExecutionPolicy Bypass -File $shopTaskScript close
    if ($LASTEXITCODE -ne 0 -or (Get-Content -LiteralPath $shopLog -Raw).Trim() -ne 'run-request') {
        throw 'shop-task.ps1 did not call the fake shop with exactly run-request.'
    }
    Set-Content -LiteralPath $shopLog -Value '' -Encoding ASCII
    & (Join-Path $PSHOME 'powershell.exe') -NoProfile -NonInteractive -ExecutionPolicy Bypass -File $shopTaskScript open
    if ($LASTEXITCODE -ne 0 -or (Get-Content -LiteralPath $shopLog -Raw).Trim() -ne 'open-request') {
        throw 'shop-task.ps1 did not call the fake shop with exactly open-request.'
    }
    Clear-Content -LiteralPath $shopLog
    & (Join-Path $PSHOME 'powershell.exe') -NoProfile -NonInteractive -ExecutionPolicy Bypass -File $shopTaskScript
    if ($LASTEXITCODE -ne 2) { throw "shop-task.ps1 returned $LASTEXITCODE for no arguments." }
    & (Join-Path $PSHOME 'powershell.exe') -NoProfile -NonInteractive -ExecutionPolicy Bypass -File $shopTaskScript close open
    if ($LASTEXITCODE -ne 2) { throw "shop-task.ps1 returned $LASTEXITCODE for two arguments." }
    & (Join-Path $PSHOME 'powershell.exe') -NoProfile -NonInteractive -ExecutionPolicy Bypass -File $shopTaskScript unknown
    if ($LASTEXITCODE -ne 2) { throw "shop-task.ps1 returned $LASTEXITCODE for an unknown argument." }
    if ((Get-Item -LiteralPath $shopLog).Length -ne 0) { throw 'An invalid shop-task.ps1 argument called the fake shop.' }

    foreach ($taskName in @($taskCloseName, $taskOpenName)) {
        Set-Content -LiteralPath $shopLog -Value '' -Encoding ASCII
        if ((Invoke-StandardProbe -Operation 'schtasks-query' -TaskName $taskName -ProgressFile '' -Folder '') -ne 0) {
            throw "The standard account could not query '$taskName' with schtasks."
        }
        if ((Invoke-StandardProbe -Operation 'schtasks-run' -TaskName $taskName -ProgressFile '' -Folder '') -ne 0) {
            throw "The standard account could not run '$taskName' with schtasks."
        }
        $expectedCall = if ($taskName -eq $taskCloseName) { 'run-request' } else { 'open-request' }
        if (-not $noInteractiveSession -and -not (Wait-ForShopCall -ExpectedCall $expectedCall -TaskName $taskName)) {
            throw "'$taskName' did not run after the standard account started it."
        }
        foreach ($operation in @('change', 'disable', 'delete')) {
            if ((Invoke-StandardProbe -Operation $operation -TaskName $taskName -ProgressFile '' -Folder '') -ne 1) {
                throw "The standard account was not refused when it tried to $operation task '$taskName'."
            }
        }
    }
    $progressFile = Join-Path $progressDirectory 'shop-progress.json'
    if ((Invoke-StandardProbe -Operation 'read' -TaskName '' -ProgressFile $progressFile -Folder $progressDirectory) -ne 0) {
        throw 'The standard account could not read the progress file.'
    }
    foreach ($operation in @('write', 'delete-progress', 'create-progress')) {
        if ((Invoke-StandardProbe -Operation $operation -TaskName '' -ProgressFile $progressFile -Folder $progressDirectory) -ne 1) {
            throw "The standard account was not refused $operation in the progress folder."
        }
    }

    $repoAclBefore = Get-Acl -LiteralPath $repoCopy
    $progressAclBefore = (Get-Acl -LiteralPath $progressDirectory).Sddl
    $taskService = New-Object -ComObject 'Schedule.Service'
    $taskService.Connect()
    $taskFolder = $taskService.GetFolder('\')
    $closeSddlBefore = $taskFolder.GetTask($taskCloseName).GetSecurityDescriptor(4)
    $composeFile = Join-Path $repoCopy 'docker-compose.yml'
    $composeAclBefore = Get-Acl -LiteralPath $composeFile
    Add-TestUsersModify -Path $composeFile -UsersSid $usersSid
    $refusedExit = Invoke-ShopTaskInstaller -Arguments @()
    Set-Acl -LiteralPath $composeFile -AclObject $composeAclBefore
    if ($refusedExit -eq 0) { throw 'shop-tasks.ps1 accepted a staff-writable docker-compose.yml.' }
    if ((Get-Acl -LiteralPath $progressDirectory).Sddl -ne $progressAclBefore) { throw 'Compose ACL refusal changed the progress folder.' }
    if ($taskFolder.GetTask($taskCloseName).GetSecurityDescriptor(4) -ne $closeSddlBefore) {
        throw 'Compose ACL refusal changed a registered task.'
    }

    $containerScript = Join-Path $scriptCopy 'container\task-test.sh'
    $containerScriptAclBefore = Get-Acl -LiteralPath $containerScript
    Add-TestUsersModify -Path $containerScript -UsersSid $usersSid
    $refusedExit = Invoke-ShopTaskInstaller -Arguments @()
    Set-Acl -LiteralPath $containerScript -AclObject $containerScriptAclBefore
    if ($refusedExit -eq 0) { throw 'shop-tasks.ps1 accepted a staff-writable scripts\container file.' }
    if ((Get-Acl -LiteralPath $progressDirectory).Sddl -ne $progressAclBefore) { throw 'Scripts ACL refusal changed the progress folder.' }
    if ($taskFolder.GetTask($taskCloseName).GetSecurityDescriptor(4) -ne $closeSddlBefore) {
        throw 'Scripts ACL refusal changed a registered task.'
    }

    $repoJunctionTarget = Join-Path $testRoot 'repo-junction-target'
    $repoJunctionPath = Join-Path (Join-Path $scriptCopy 'container') 'repo-junction'
    $null = New-Item -ItemType Directory -Path $repoJunctionTarget -Force
    $null = New-Item -ItemType Junction -Path $repoJunctionPath -Target $repoJunctionTarget
    $repoJunctionTargetSddlBefore = (Get-Acl -LiteralPath $repoJunctionTarget).Sddl
    $refusedExit = Invoke-ShopTaskInstaller -Arguments @()
    Remove-Item -LiteralPath $repoJunctionPath -Force
    if ($refusedExit -eq 0) { throw 'shop-tasks.ps1 accepted a link in the protected task paths.' }
    if ((Get-Acl -LiteralPath $progressDirectory).Sddl -ne $progressAclBefore) { throw 'Repo link refusal changed the progress folder.' }
    if ((Get-Acl -LiteralPath $repoJunctionTarget).Sddl -ne $repoJunctionTargetSddlBefore) {
        throw 'Repo link refusal changed its target access rules.'
    }
    if ($taskFolder.GetTask($taskCloseName).GetSecurityDescriptor(4) -ne $closeSddlBefore) {
        throw 'Repo link refusal changed a registered task.'
    }

    $staffOwnedFile = Join-Path $progressDirectory 'staff-owned.txt'
    [System.IO.File]::WriteAllText($staffOwnedFile, 'staff data', [System.Text.Encoding]::ASCII)
    $staffOwnedAcl = Get-Acl -LiteralPath $staffOwnedFile
    $staffOwnedAcl.SetOwner([System.Security.Principal.SecurityIdentifier]::new($userSid))
    Set-Acl -LiteralPath $staffOwnedFile -AclObject $staffOwnedAcl
    $staffOwnedSddlBefore = (Get-Acl -LiteralPath $staffOwnedFile).Sddl
    $staffOwnedContents = [System.IO.File]::ReadAllText($staffOwnedFile)
    $refusedExit = Invoke-ShopTaskInstaller -Arguments @()
    if ($refusedExit -eq 0) { throw 'shop-tasks.ps1 accepted a progress file owned by the standard account.' }
    if ((Get-Acl -LiteralPath $progressDirectory).Sddl -ne $progressAclBefore) { throw 'Staff-owned progress file refusal changed the progress folder.' }
    if ((Get-Acl -LiteralPath $staffOwnedFile).Sddl -ne $staffOwnedSddlBefore -or
        [System.IO.File]::ReadAllText($staffOwnedFile) -ne $staffOwnedContents) {
        throw 'Refusing a staff-owned progress file changed the file.'
    }
    if ($taskFolder.GetTask($taskCloseName).GetSecurityDescriptor(4) -ne $closeSddlBefore) {
        throw 'Staff-owned progress file refusal changed a registered task.'
    }
    $staffOwnedAcl = Get-Acl -LiteralPath $staffOwnedFile
    $staffOwnedAcl.SetOwner([System.Security.Principal.SecurityIdentifier]::new($shopSid))
    Set-Acl -LiteralPath $staffOwnedFile -AclObject $staffOwnedAcl
    Remove-Item -LiteralPath $staffOwnedFile -Force

    $usersWriteRule = [System.Security.AccessControl.FileSystemAccessRule]::new(
        ([System.Security.Principal.SecurityIdentifier]::new($usersSid)),
        [System.Security.AccessControl.FileSystemRights]::Modify,
        ([System.Security.AccessControl.InheritanceFlags]::ContainerInherit -bor [System.Security.AccessControl.InheritanceFlags]::ObjectInherit),
        [System.Security.AccessControl.PropagationFlags]::None,
        [System.Security.AccessControl.AccessControlType]::Allow)
    $repoAcl = Get-Acl -LiteralPath $repoCopy
    $repoAcl.AddAccessRule($usersWriteRule)
    Set-Acl -LiteralPath $repoCopy -AclObject $repoAcl
    $refusedExit = Invoke-ShopTaskInstaller -Arguments @()
    Set-Acl -LiteralPath $repoCopy -AclObject $repoAclBefore
    if ($refusedExit -eq 0) { throw 'shop-tasks.ps1 accepted a repo folder writable by Users.' }
    if ((Get-Acl -LiteralPath $composeFile).Sddl -ne $composeAclBefore.Sddl -or
        (Get-Acl -LiteralPath $containerScript).Sddl -ne $containerScriptAclBefore.Sddl) {
        throw 'Repo ACL refusal left protected files with changed access rules.'
    }
    if (-not (Get-ScheduledTask -TaskName $taskCloseName -ErrorAction SilentlyContinue)) { throw 'Repo ACL refusal removed the close task.' }
    if ((Get-Acl -LiteralPath $progressDirectory).Sddl -ne $progressAclBefore) { throw 'Repo ACL refusal changed the progress folder.' }
    if ($taskFolder.GetTask($taskCloseName).GetSecurityDescriptor(4) -ne $closeSddlBefore) {
        throw 'Repo ACL refusal changed a registered task.'
    }

    $removeExit = Invoke-ShopTaskInstaller -Arguments @('--remove')
    if ($removeExit -ne 0) { throw "shop-tasks.ps1 --remove failed with exit code $removeExit." }
    $removeExit = Invoke-ShopTaskInstaller -Arguments @('--remove')
    if ($removeExit -ne 0) { throw "Second shop-tasks.ps1 --remove failed with exit code $removeExit." }
    if (Get-ScheduledTask -TaskName $taskCloseName -ErrorAction SilentlyContinue) { throw 'The close task remains after --remove.' }
    if (Get-ScheduledTask -TaskName $taskOpenName -ErrorAction SilentlyContinue) { throw 'The open task remains after --remove.' }
    if (-not (Test-Path -LiteralPath $progressDirectory -PathType Container)) { throw '--remove deleted the progress folder.' }
    $registered = $false

    $ownedProgress = Join-Path $testRoot 'progress-owned-by-staff'
    $null = New-Item -ItemType Directory -Path $ownedProgress -Force
    $ownedAcl = Get-Acl -LiteralPath $ownedProgress
    $ownedAcl.SetOwner([System.Security.Principal.SecurityIdentifier]::new($userSid))
    Set-Acl -LiteralPath $ownedProgress -AclObject $ownedAcl
    $ownedSddlBefore = (Get-Acl -LiteralPath $ownedProgress).Sddl
    $env:OSPOS_PROGRESS_DIR = $ownedProgress
    if ((Invoke-ShopTaskInstaller -Arguments @()) -eq 0) { throw 'shop-tasks.ps1 accepted a progress folder owned by the standard account.' }
    if (Get-ScheduledTask -TaskName $taskCloseName -ErrorAction SilentlyContinue) { throw 'A task was registered after refusing the staff-owned progress folder.' }
    if ((Get-Acl -LiteralPath $ownedProgress).Sddl -ne $ownedSddlBefore) { throw 'Refusing the staff-owned progress folder changed its access rules.' }

    $junctionTarget = Join-Path $testRoot 'junction-target'
    $junctionPath = Join-Path $testRoot 'progress-junction'
    $null = New-Item -ItemType Directory -Path $junctionTarget -Force
    $null = New-Item -ItemType Junction -Path $junctionPath -Target $junctionTarget
    $junctionTargetSddlBefore = (Get-Acl -LiteralPath $junctionTarget).Sddl
    $env:OSPOS_PROGRESS_DIR = $junctionPath
    if ((Invoke-ShopTaskInstaller -Arguments @()) -eq 0) { throw 'shop-tasks.ps1 accepted a progress-folder junction.' }
    if (Get-ScheduledTask -TaskName $taskCloseName -ErrorAction SilentlyContinue) { throw 'A task was registered after refusing the progress junction.' }
    if ((Get-Acl -LiteralPath $junctionTarget).Sddl -ne $junctionTargetSddlBefore) { throw 'Refusing the progress junction changed its target access rules.' }

} catch {
    $scriptFailure = $_
} finally {
    Remove-TestShopTasks
    foreach ($name in $environmentNames) { [Environment]::SetEnvironmentVariable($name, $oldEnvironment[$name], 'Process') }
    if ($createdUser) {
        try { Remove-LocalUser -Name $createdUser -ErrorAction Stop } catch { }
    }
    if (Test-Path -LiteralPath $testRoot) {
        try { Remove-Item -LiteralPath $testRoot -Recurse -Force -ErrorAction Stop } catch { }
    }
}

$allTasksAfterCleanup = @(Get-ScheduledTask -ErrorAction Stop)
$remainingTasks = @($allTasksAfterCleanup | Where-Object { $_.TaskName -ceq $taskCloseName -or $_.TaskName -ceq $taskOpenName })
if ($remainingTasks.Count -gt 0) { throw "Temporary shop tasks remain: $($remainingTasks -join ', ')" }
$allLocalUsersAfterCleanup = @(Get-LocalUser -ErrorAction Stop)
if ($createdUser) {
    $remainingUsers = @($allLocalUsersAfterCleanup | Where-Object {
        $_.Name -ceq $createdUser -or ($userSid -and $_.SID.Value -eq $userSid)
    })
    if ($remainingUsers.Count -gt 0) { throw "Temporary standard account '$createdUser' remains with SID $userSid." }
}
if ($scriptFailure) { throw $scriptFailure }
Write-Output 'Windows shop task registration and access tests passed.'
# The refused installs above leave exit code 1 behind, which GitHub would report as a failure.
exit 0
