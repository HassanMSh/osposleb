$ErrorActionPreference = 'Stop'

# Return an account name for an ACL identity, or its SID when no name resolves.
function Get-IdentityName {
    param([string]$Identity)

    if ($Identity -match '^S-\d-') {
        try {
            return ([System.Security.Principal.SecurityIdentifier]::new($Identity)).Translate([System.Security.Principal.NTAccount]).Value
        } catch {
            return $Identity
        }
    }
    try {
        $sid = ([System.Security.Principal.NTAccount]::new($Identity)).Translate([System.Security.Principal.SecurityIdentifier])
        return $sid.Translate([System.Security.Principal.NTAccount]).Value
    } catch {
        return $Identity
    }
}

# Return the SID of an account given as a SID or a name; Task Scheduler returns local accounts without the PC name.
function Get-AccountSid {
    param([string]$Account)

    if ($Account -match '^S-\d-') { return $Account }
    return ([System.Security.Principal.NTAccount]::new($Account)).Translate([System.Security.Principal.SecurityIdentifier]).Value
}

# Refuse when an account outside the fixed task principals can change a path in a way selected by the caller.
function Assert-PathProtected {
    param([string]$Path, [string[]]$AllowedSids, [long]$RightsMask)

    if (-not (Test-Path -LiteralPath $Path)) { throw "Required task path is missing: $Path" }
    $item = Get-Item -LiteralPath $Path -Force
    if (($item.Attributes -band [System.IO.FileAttributes]::ReparsePoint) -ne 0) {
        throw "$Path is a link or junction. Nothing was changed."
    }
    $acl = Get-Acl -LiteralPath $Path
    $ownerSid = $acl.GetOwner([System.Security.Principal.SecurityIdentifier]).Value
    if ($ownerSid -notin $AllowedSids) {
        $ownerName = Get-IdentityName -Identity $acl.Owner
        throw "$Path can be changed by $ownerName because that account owns it. Nothing was changed."
    }
    foreach ($rule in @($acl.GetAccessRules($true, $true, [System.Security.Principal.SecurityIdentifier]))) {
        if ($rule.AccessControlType -ne [System.Security.AccessControl.AccessControlType]::Allow) { continue }
        if ($item.PSIsContainer -and
            (($rule.PropagationFlags -band [System.Security.AccessControl.PropagationFlags]::InheritOnly) -ne 0)) { continue }
        if ($rule.IdentityReference.Value -in $AllowedSids) { continue }
        if (([long]$rule.FileSystemRights -band $RightsMask) -ne 0) {
            $accountName = Get-IdentityName -Identity $rule.IdentityReference.Value
            throw "$Path can be changed by $accountName. Nothing was changed."
        }
    }
}

# Refuse when another account can rename or replace a folder above the given one.
function Assert-ParentsProtected {
    param([string]$Path, [string[]]$AllowedSids, [long]$RightsMask)

    $driveRoot = [System.IO.Path]::GetPathRoot($Path)
    $parent = Split-Path -Parent $Path
    while (-not [string]::IsNullOrWhiteSpace($parent)) {
        $isDriveRoot = [string]::Equals($parent.TrimEnd([char[]]@('\', '/')), $driveRoot.TrimEnd([char[]]@('\', '/')), [System.StringComparison]::OrdinalIgnoreCase)
        $pathRightsMask = $RightsMask
        if ($isDriveRoot) {
            $pathRightsMask = $pathRightsMask -bxor [long][System.Security.AccessControl.FileSystemRights]::Delete
        }
        Assert-PathProtected -Path $parent -AllowedSids $AllowedSids -RightsMask $pathRightsMask
        if ($isDriveRoot) { return }
        $parent = Split-Path -Parent $parent
    }
    throw "Could not find the drive root above $Path. Nothing was changed."
}

# Refuse when another account can change the client folder, what is directly in it, or its secrets folder.
function Assert-ClientProtected {
    param([string]$Path, [string[]]$AllowedSids, [long]$RightsMask)

    try {
        if (-not (Test-Path -LiteralPath (Join-Path $Path 'secrets') -PathType Container)) { throw "The secrets folder is missing in $Path." }
        Assert-PathProtected -Path $Path -AllowedSids $AllowedSids -RightsMask $RightsMask
        foreach ($item in @(Get-ChildItem -LiteralPath $Path -Force -ErrorAction Stop)) {
            Assert-PathProtected -Path $item.FullName -AllowedSids $AllowedSids -RightsMask $RightsMask
        }
    } catch {
        throw "The client folder is not safely protected. Run ./shop install in the shop account first, which closes this folder. $($_.Exception.Message)"
    }
}

# Refuse an unsafe progress folder, file, or owner before changing any task or folder.
function Assert-ProgressFolderSafe {
    param([string]$Path, [string[]]$AllowedOwnerSids)

    if (-not (Test-Path -LiteralPath $Path)) { return }
    $rootItem = Get-Item -LiteralPath $Path -Force
    if (-not $rootItem.PSIsContainer) { throw "Progress path is not a folder: $Path. Nothing was changed." }
    $pending = @($rootItem)
    while ($pending.Count -gt 0) {
        $item = $pending[0]
        if ($pending.Count -gt 1) { $pending = @($pending | Select-Object -Skip 1) } else { $pending = @() }
        if (($item.Attributes -band [System.IO.FileAttributes]::ReparsePoint) -ne 0) {
            throw "Progress path is a link or junction: $($item.FullName). Nothing was changed."
        }
        $acl = Get-Acl -LiteralPath $item.FullName
        $ownerSid = $acl.GetOwner([System.Security.Principal.SecurityIdentifier]).Value
        if ($ownerSid -notin $AllowedOwnerSids) {
            $ownerName = Get-IdentityName -Identity $acl.Owner
            throw "Progress path $($item.FullName) is owned by $ownerName. Nothing was changed."
        }
        if ($item.PSIsContainer) {
            foreach ($child in @(Get-ChildItem -LiteralPath $item.FullName -Force -ErrorAction Stop)) {
                $pending += $child
            }
        }
    }
}

# List every protected task source path without traversing a link or junction.
function Get-RepoTaskPaths {
    param([string]$RepoRoot)

    $paths = @($RepoRoot, (Join-Path $RepoRoot 'shop'))
    foreach ($composeFile in @(Get-ChildItem -LiteralPath $RepoRoot -Filter 'docker-compose*.yml' -File -Force -ErrorAction Stop)) {
        $paths += $composeFile.FullName
    }
    foreach ($root in @((Join-Path $RepoRoot 'scripts'), (Join-Path $RepoRoot 'docker'))) {
        if (-not (Test-Path -LiteralPath $root)) { throw "Required task path is missing: $root" }
        $rootItem = Get-Item -LiteralPath $root -Force
        if (-not $rootItem.PSIsContainer) { throw "Required task path is not a folder: $root" }
        $pending = @($rootItem)
        while ($pending.Count -gt 0) {
            $item = $pending[0]
            if ($pending.Count -gt 1) { $pending = @($pending | Select-Object -Skip 1) } else { $pending = @() }
            $paths += $item.FullName
            if ($item.PSIsContainer -and (($item.Attributes -band [System.IO.FileAttributes]::ReparsePoint) -eq 0)) {
                foreach ($child in @(Get-ChildItem -LiteralPath $item.FullName -Force -ErrorAction Stop)) {
                    $pending += $child
                }
            }
        }
    }
    return $paths
}

# Return an access mask with generic file rights replaced by the rights they stand for.
function Get-MappedFileRights {
    param([int]$Mask)

    $mapped = $Mask -band 0x1FFFFF
    if ($Mask -band 0x10000000) { $mapped = $mapped -bor 0x1F01FF }
    if ($Mask -band 0x20000000) { $mapped = $mapped -bor 0x1200A0 }
    if ($Mask -band 0x40000000) { $mapped = $mapped -bor 0x120116 }
    if ($Mask -lt 0) { $mapped = $mapped -bor 0x120089 }
    return $mapped
}

# Throw unless the task gives exactly the intended rights: full for SYSTEM, Administrators and the shop account, read and start for people signed in at this PC.
function Assert-TaskSecurityDescriptor {
    param([string]$Sddl, [string]$ShopSid)

    $expected = @{ 'S-1-5-18' = 0x1F01FF; 'S-1-5-32-544' = 0x1F01FF; $ShopSid = 0x1F01FF; 'S-1-5-4' = 0x1200A9 }
    $descriptor = [System.Security.AccessControl.RawSecurityDescriptor]::new($Sddl)
    if ($null -eq $descriptor.DiscretionaryAcl) { throw "Task has no access rules: $Sddl" }
    $actual = @{}
    foreach ($ace in $descriptor.DiscretionaryAcl) {
        if ($ace -isnot [System.Security.AccessControl.CommonAce] -or
            $ace.AceQualifier -ne [System.Security.AccessControl.AceQualifier]::AccessAllowed) {
            throw "Task has a deny or unsupported access rule: $Sddl"
        }
        $sid = $ace.SecurityIdentifier.Value
        $actual[$sid] = [int]$actual[$sid] -bor (Get-MappedFileRights $ace.AccessMask)
    }
    foreach ($sid in $actual.Keys) {
        if (-not $expected.ContainsKey($sid) -or $actual[$sid] -ne $expected[$sid]) { throw "Task gives unexpected rights to ${sid}: $Sddl" }
    }
    if ($actual.Count -ne $expected.Count) { throw "Task is missing an expected access rule: $Sddl" }
}

# Verify the registered task definition and its returned security descriptor.
function Assert-RegisteredShopTask {
    param([object]$Folder, [string]$TaskName, [string]$Mode, [string]$RepoRoot, [string]$ShopAccount, [string]$ShopSid)

    $task = $Folder.GetTask($TaskName)
    $definition = $task.Definition
    if ((Get-AccountSid $definition.Principal.UserId) -ne $ShopSid) { throw "Task '$TaskName' has the wrong account: $($definition.Principal.UserId)." }
    if ([int]$definition.Principal.LogonType -ne 3) { throw "Task '$TaskName' does not use an interactive token." }
    if ([int]$definition.Principal.RunLevel -ne 0) { throw "Task '$TaskName' is not limited to the standard run level." }
    if ($definition.Triggers.Count -ne 0) { throw "Task '$TaskName' unexpectedly has a trigger." }
    if (-not $definition.Settings.AllowDemandStart) { throw "Task '$TaskName' does not allow demand starts." }
    if ([int]$definition.Settings.MultipleInstances -ne 2) { throw "Task '$TaskName' does not ignore new instances." }
    if ([string]$definition.Settings.ExecutionTimeLimit -notin @('PT20M', '00:20:00')) { throw "Task '$TaskName' has the wrong execution time limit." }
    if ($definition.Settings.DisallowStartIfOnBatteries -or $definition.Settings.StopIfGoingOnBatteries) {
        throw "Task '$TaskName' is restricted on battery power."
    }
    if ($definition.Actions.Count -ne 1) { throw "Task '$TaskName' does not have exactly one action." }
    $action = $definition.Actions.Item(1)
    $taskScript = Join-Path $RepoRoot 'scripts\shop-task.ps1'
    $expectedArguments = '-NoProfile -NonInteractive -ExecutionPolicy Bypass -WindowStyle Hidden -File "' + $taskScript + '" ' + $Mode
    if ($action.Path -ne 'powershell.exe' -or $action.Arguments -ne $expectedArguments -or $action.WorkingDirectory -ne $RepoRoot) {
        throw "Task '$TaskName' has an unexpected action."
    }
    $sddl = $task.GetSecurityDescriptor(4)
    Assert-TaskSecurityDescriptor -Sddl $sddl -ShopSid $ShopSid
}

# Remove a task by name after checking that the task folder contains it.
function Remove-ShopTask {
    param([object]$Folder, [string]$TaskName)

    $exists = $false
    foreach ($task in @($Folder.GetTasks(1))) {
        if ($task.Name -eq $TaskName) { $exists = $true; break }
    }
    if (-not $exists) { return }
    $Folder.DeleteTask($TaskName, 0)
}

# Give a folder full access for SYSTEM, Administrators and the shop account, read access for Users, on its contents too only when asked, and nothing else.
function Set-StaffReadOnlyAccess {
    param([string]$Path, [string]$ShopSid, [string]$SystemSid, [string]$AdministratorsSid, [string]$UsersSid, [bool]$IncludeContents)

    if (-not (Test-Path -LiteralPath $Path)) { $null = New-Item -ItemType Directory -Path $Path -Force }
    $acl = Get-Acl -LiteralPath $Path
    $acl.SetAccessRuleProtection($true, $false)
    foreach ($rule in @($acl.Access)) { $null = $acl.RemoveAccessRuleSpecific($rule) }
    $inheritance = [System.Security.AccessControl.InheritanceFlags]::ContainerInherit -bor
        [System.Security.AccessControl.InheritanceFlags]::ObjectInherit
    $fullControl = [System.Security.AccessControl.FileSystemRights]::FullControl
    $readAndExecute = [System.Security.AccessControl.FileSystemRights]::ReadAndExecute -bor
        [System.Security.AccessControl.FileSystemRights]::Synchronize
    foreach ($sid in @($SystemSid, $AdministratorsSid, $ShopSid)) {
        $rule = [System.Security.AccessControl.FileSystemAccessRule]::new(
            ([System.Security.Principal.SecurityIdentifier]::new($sid)), $fullControl, $inheritance,
            [System.Security.AccessControl.PropagationFlags]::None, [System.Security.AccessControl.AccessControlType]::Allow)
        $acl.AddAccessRule($rule)
    }
    $usersInheritance = if ($IncludeContents) { $inheritance } else { [System.Security.AccessControl.InheritanceFlags]::None }
    $usersRule = [System.Security.AccessControl.FileSystemAccessRule]::new(
        ([System.Security.Principal.SecurityIdentifier]::new($UsersSid)), $readAndExecute, $usersInheritance,
        [System.Security.AccessControl.PropagationFlags]::None, [System.Security.AccessControl.AccessControlType]::Allow)
    $acl.AddAccessRule($usersRule)
    Set-Acl -LiteralPath $Path -AclObject $acl
}

# Throw unless a folder has exactly the access that Set-StaffReadOnlyAccess gives.
function Assert-StaffReadOnlyAccess {
    param([string]$Path, [string]$ShopSid, [string]$SystemSid, [string]$AdministratorsSid, [string]$UsersSid, [bool]$IncludeContents)

    $acl = Get-Acl -LiteralPath $Path
    if (-not $acl.AreAccessRulesProtected) { throw "Folder still inherits access rules: $Path" }
    $rules = @($acl.GetAccessRules($true, $true, [System.Security.Principal.SecurityIdentifier]))
    if ($rules.Count -ne 4) { throw "Folder has an unexpected number of access rules: $Path" }
    $expected = @{}
    $expected[$SystemSid] = [System.Security.AccessControl.FileSystemRights]::FullControl
    $expected[$AdministratorsSid] = [System.Security.AccessControl.FileSystemRights]::FullControl
    $expected[$ShopSid] = [System.Security.AccessControl.FileSystemRights]::FullControl
    $expected[$UsersSid] = [System.Security.AccessControl.FileSystemRights]::ReadAndExecute -bor
        [System.Security.AccessControl.FileSystemRights]::Synchronize
    $inheritance = [System.Security.AccessControl.InheritanceFlags]::ContainerInherit -bor
        [System.Security.AccessControl.InheritanceFlags]::ObjectInherit
    foreach ($rule in $rules) {
        $sid = $rule.IdentityReference.Value
        $expectedInheritance = if ($sid -eq $UsersSid -and -not $IncludeContents) { [System.Security.AccessControl.InheritanceFlags]::None } else { $inheritance }
        if (-not $expected.ContainsKey($sid) -or
            $rule.AccessControlType -ne [System.Security.AccessControl.AccessControlType]::Allow -or
            $rule.IsInherited -or $rule.FileSystemRights -ne $expected[$sid] -or
            $rule.InheritanceFlags -ne $expectedInheritance -or
            $rule.PropagationFlags -ne [System.Security.AccessControl.PropagationFlags]::None) {
            throw "Folder has an unexpected access rule for ${sid}: $Path"
        }
        $null = $expected.Remove($sid)
    }
    if ($expected.Count -ne 0) { throw "Folder is missing an expected access rule: $Path" }
}

# Register one interactive, demand-start task and remove it if its read-back check fails.
function Register-ShopTask {
    param([object]$Folder, [string]$TaskName, [string]$Mode, [string]$RepoRoot, [string]$ShopAccount, [string]$ShopSid)

    $definition = $script:taskService.NewTask(0)
    $definition.RegistrationInfo.Description = "OSPOS fixed $Mode shop task."
    $definition.Settings.Enabled = $true
    $definition.Settings.AllowDemandStart = $true
    $definition.Settings.MultipleInstances = 2
    $definition.Settings.ExecutionTimeLimit = 'PT20M'
    $definition.Settings.DisallowStartIfOnBatteries = $false
    $definition.Settings.StopIfGoingOnBatteries = $false
    $definition.Principal.UserId = $ShopAccount
    $definition.Principal.LogonType = 3
    $definition.Principal.RunLevel = 0
    $taskScript = Join-Path $RepoRoot 'scripts\shop-task.ps1'
    $action = $definition.Actions.Create(0)
    $action.Path = 'powershell.exe'
    $action.Arguments = '-NoProfile -NonInteractive -ExecutionPolicy Bypass -WindowStyle Hidden -File "' + $taskScript + '" ' + $Mode
    $action.WorkingDirectory = $RepoRoot
    $sddl = "D:P(A;;FA;;;SY)(A;;FA;;;BA)(A;;FA;;;$ShopSid)(A;;GRGX;;;IU)"
    $null = $Folder.RegisterTaskDefinition($TaskName, $definition, 6, $ShopAccount, $null, 3, $sddl)
    try {
        Assert-RegisteredShopTask -Folder $Folder -TaskName $TaskName -Mode $Mode -RepoRoot $RepoRoot -ShopAccount $ShopAccount -ShopSid $ShopSid
    } catch {
        try { Remove-ShopTask -Folder $Folder -TaskName $TaskName } catch { Write-Warning "Could not remove task '$TaskName' after read-back failed." }
        throw
    }
}

if ($MyInvocation.InvocationName -ne '.') {
    $removeTasks = $false
    if ($args.Count -eq 1 -and $args[0] -eq '--remove') { $removeTasks = $true }
    elseif ($args.Count -ne 0) { throw 'Use this script with no arguments or --remove.' }

    $repoRoot = [System.IO.Path]::GetFullPath((Join-Path $PSScriptRoot '..'))
    $closeTaskName = if ($env:OSPOS_CLOSE_TASK_NAME) { $env:OSPOS_CLOSE_TASK_NAME } else { 'OSPOS close shop' }
    $openTaskName = if ($env:OSPOS_OPEN_TASK_NAME) { $env:OSPOS_OPEN_TASK_NAME } else { 'OSPOS open shop' }
    if ([string]::IsNullOrWhiteSpace($closeTaskName) -or [string]::IsNullOrWhiteSpace($openTaskName) -or
        $closeTaskName -match '[\\/]' -or $openTaskName -match '[\\/]') {
        throw 'The shop task names must be non-empty names in the Task Scheduler root folder.'
    }
    if ($closeTaskName -eq $openTaskName) { throw 'The close and open task names must be different.' }
    $progressDirectory = if ($env:OSPOS_PROGRESS_DIR) { [System.IO.Path]::GetFullPath($env:OSPOS_PROGRESS_DIR) } else { 'C:\ProgramData\OSPOS' }
    $identity = [System.Security.Principal.WindowsIdentity]::GetCurrent()
    $shopAccount = $identity.Name
    $shopSid = $identity.User.Value
    $systemSid = 'S-1-5-18'
    $administratorsSid = 'S-1-5-32-544'
    $usersSid = 'S-1-5-32-545'
    $trustedInstallerSid = 'S-1-5-80-956008885-3418522649-1831038044-1853292631-2271478464'
    $creatorOwnerSid = 'S-1-3-0'
    $service = New-Object -ComObject 'Schedule.Service'
    $service.Connect()
    $folder = $service.GetFolder('\')

    if ($removeTasks) {
        $errors = @()
        foreach ($taskName in @($closeTaskName, $openTaskName)) {
            try { Remove-ShopTask -Folder $folder -TaskName $taskName } catch { $errors += "$taskName`: $($_.Exception.Message)" }
        }
        if ($errors.Count -gt 0) { throw "Could not remove every shop task: $($errors -join '; ')" }
        exit 0
    }

    $allowedRepoSids = @($systemSid, $administratorsSid, $trustedInstallerSid, $creatorOwnerSid, $shopSid)
    $protectedFileRightsMask = [long]([int][System.Security.AccessControl.FileSystemRights]::WriteData -bor
        [int][System.Security.AccessControl.FileSystemRights]::AppendData -bor
        [int][System.Security.AccessControl.FileSystemRights]::CreateFiles -bor
        [int][System.Security.AccessControl.FileSystemRights]::CreateDirectories -bor
        [int][System.Security.AccessControl.FileSystemRights]::WriteAttributes -bor
        [int][System.Security.AccessControl.FileSystemRights]::WriteExtendedAttributes -bor
        [int][System.Security.AccessControl.FileSystemRights]::Delete -bor
        [int][System.Security.AccessControl.FileSystemRights]::DeleteSubdirectoriesAndFiles -bor
        [int][System.Security.AccessControl.FileSystemRights]::ChangePermissions -bor
        [int][System.Security.AccessControl.FileSystemRights]::TakeOwnership -bor
        0x10000000 -bor 0x40000000)
    $parentRightsMask = [long]([int][System.Security.AccessControl.FileSystemRights]::Delete -bor
        [int][System.Security.AccessControl.FileSystemRights]::DeleteSubdirectoriesAndFiles -bor
        [int][System.Security.AccessControl.FileSystemRights]::ChangePermissions -bor
        [int][System.Security.AccessControl.FileSystemRights]::TakeOwnership -bor
        0x10000000)
    Assert-ParentsProtected -Path $repoRoot -AllowedSids $allowedRepoSids -RightsMask $parentRightsMask
    foreach ($path in @(Get-RepoTaskPaths -RepoRoot $repoRoot)) {
        Assert-PathProtected -Path $path -AllowedSids $allowedRepoSids -RightsMask $protectedFileRightsMask
    }

    $clientInstallMessage = 'Run ./shop install in the shop account first, which closes this folder.'
    if ([string]::IsNullOrWhiteSpace($env:OSPOS_DATA_DIR)) {
        throw "OSPOS_DATA_DIR is missing or empty. $clientInstallMessage Nothing was changed."
    }
    $clientDirectory = [System.IO.Path]::GetFullPath($env:OSPOS_DATA_DIR)
    if (-not (Test-Path -LiteralPath $clientDirectory -PathType Container)) {
        throw "The client folder is missing or is not a folder. $clientInstallMessage Nothing was changed."
    }
    Assert-ClientProtected -Path $clientDirectory -AllowedSids $allowedRepoSids -RightsMask $protectedFileRightsMask
    # Signed-in users may rename a folder made directly under C:\, such as C:\OSPOS, and put their own client folder in its place.
    $clientParent = Split-Path -Parent $clientDirectory
    $closeClientParent = $clientParent -ne [System.IO.Path]::GetPathRoot($clientDirectory)
    if ($closeClientParent) {
        Assert-PathProtected -Path $clientParent -AllowedSids $allowedRepoSids -RightsMask 0
        Assert-ParentsProtected -Path $clientParent -AllowedSids $allowedRepoSids -RightsMask $parentRightsMask
    }
    Assert-ProgressFolderSafe -Path $progressDirectory -AllowedOwnerSids @($systemSid, $administratorsSid, $shopSid)

    if ($closeClientParent) {
        Set-StaffReadOnlyAccess -Path $clientParent -ShopSid $shopSid -SystemSid $systemSid -AdministratorsSid $administratorsSid -UsersSid $usersSid -IncludeContents $false
        Assert-StaffReadOnlyAccess -Path $clientParent -ShopSid $shopSid -SystemSid $systemSid -AdministratorsSid $administratorsSid -UsersSid $usersSid -IncludeContents $false
        # Check the owner and the client folder again: until now the folder could be replaced.
        Assert-PathProtected -Path $clientParent -AllowedSids $allowedRepoSids -RightsMask $protectedFileRightsMask
        Assert-ClientProtected -Path $clientDirectory -AllowedSids $allowedRepoSids -RightsMask $protectedFileRightsMask
    }
    Set-StaffReadOnlyAccess -Path $progressDirectory -ShopSid $shopSid -SystemSid $systemSid -AdministratorsSid $administratorsSid -UsersSid $usersSid -IncludeContents $true
    $progressFile = Join-Path $progressDirectory 'shop-progress.json'
    if (Test-Path -LiteralPath $progressFile) { Remove-Item -LiteralPath $progressFile -Force -ErrorAction Stop }
    Assert-StaffReadOnlyAccess -Path $progressDirectory -ShopSid $shopSid -SystemSid $systemSid -AdministratorsSid $administratorsSid -UsersSid $usersSid -IncludeContents $true
    $script:taskService = $service
    $registeredNames = @()
    try {
        Register-ShopTask -Folder $folder -TaskName $closeTaskName -Mode 'close' -RepoRoot $repoRoot -ShopAccount $shopAccount -ShopSid $shopSid
        $registeredNames += $closeTaskName
        Register-ShopTask -Folder $folder -TaskName $openTaskName -Mode 'open' -RepoRoot $repoRoot -ShopAccount $shopAccount -ShopSid $shopSid
        $registeredNames += $openTaskName
    } catch {
        foreach ($taskName in $registeredNames) {
            try { Remove-ShopTask -Folder $folder -TaskName $taskName } catch { Write-Warning "Could not remove task '$taskName' after registration failed." }
        }
        throw
    }
    Write-Output "Registered '$closeTaskName' and '$openTaskName'."
}
