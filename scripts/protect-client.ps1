$ErrorActionPreference = 'Stop'

$dataArg = $null
$clientOnly = $false

# Print the Windows client folder protection help.
function Show-Help {
    @'
Usage: scripts/protect-client.ps1 --data-directory <directory> [--client-only]

Limit the client folder to SYSTEM, Administrators and the shop's Windows account, and the
secrets folder to the shop's Windows account only. Run it from the account that installed
the shop. It refuses to run from another account and then changes nothing.

--client-only protects only a new, empty client folder. Setup uses it before the secrets exist.
'@ | Write-Output
}

for ($index = 0; $index -lt $args.Count; $index++) {
    switch ($args[$index]) {
        '--help' { Show-Help; exit 0 }
        '-h' { Show-Help; exit 0 }
        '--data-directory' {
            if ($index + 1 -ge $args.Count) { throw '--data-directory needs a directory.' }
            if ($null -ne $dataArg) { throw '--data-directory was given more than once.' }
            $dataArg = $args[++$index]
        }
        '--client-only' { $clientOnly = $true }
        default { throw "Unknown option: $($args[$index])" }
    }
}

if ($null -eq $dataArg) { throw '--data-directory is required.' }
$dataDirectory = [System.IO.Path]::GetFullPath($dataArg).TrimEnd('\', '/')
if (-not (Test-Path -LiteralPath $dataDirectory -PathType Container)) { throw "The client folder does not exist: $dataDirectory" }
$volume = Get-Volume -DriveLetter ([System.IO.Path]::GetPathRoot($dataDirectory).Substring(0, 1)) -ErrorAction Stop
if ($null -eq $volume -or $volume.FileSystem -ne 'NTFS') { throw 'The client folder must be on NTFS so its access can be protected.' }

$identity = [System.Security.Principal.WindowsIdentity]::GetCurrent()
$account = $identity.Name
$accountSid = $identity.User.Value
$systemSid = 'S-1-5-18'
$administratorsSid = 'S-1-5-32-544'
$secretsDirectory = Join-Path $dataDirectory 'secrets'
$httpsDirectory = Join-Path $dataDirectory 'https'
$privateDirectory = Join-Path $httpsDirectory 'private'
$configFile = Join-Path $dataDirectory 'ospos.conf'
$notChanged = 'Nothing was changed.'
$notFinished = 'The shop keeps running. Sign in to the Windows account that installed the shop and run ./shop install again, or ask for help. Do not run icacls by hand.'

# Return the access rules of a file or folder that name someone, by SID.
function Get-Rules([string]$path, [bool]$inherited) {
    return @((Get-Acl -LiteralPath $path).GetAccessRules($true, $inherited, [System.Security.Principal.SecurityIdentifier]))
}

# Return the files and folders that follow the client folder: everything except the secrets and the private keys.
function Get-FollowingItems {
    $items = @()
    foreach ($child in @(Get-ChildItem -LiteralPath $dataDirectory -Force)) {
        if ($child.FullName -eq $secretsDirectory) { continue }
        if ($child.FullName -eq $httpsDirectory) {
            $items += $child
            foreach ($httpsChild in @(Get-ChildItem -LiteralPath $httpsDirectory -Force)) {
                if ($httpsChild.FullName -eq $privateDirectory) { continue }
                $items += $httpsChild
                if ($httpsChild.PSIsContainer) { $items += @(Get-ChildItem -LiteralPath $httpsChild.FullName -Recurse -Force) }
            }
            continue
        }
        $items += $child
        if ($child.PSIsContainer) { $items += @(Get-ChildItem -LiteralPath $child.FullName -Recurse -Force) }
    }
    return $items
}

# Give a folder exactly the listed SIDs, and remove every other account that was added to it by hand.
function Set-FolderAccess([string]$path, [string[]]$sids, [string]$failure) {
    $grants = @($sids | ForEach-Object { "*$_`:(OI)(CI)F" })
    # Protect only the folder. /T would also replace the access of the files inside and lock them (#321).
    & icacls $path /inheritance:r /grant:r @grants /Q
    if ($LASTEXITCODE -ne 0) { throw "icacls could not protect $path. $failure" }
    foreach ($sid in @(Get-Rules $path $true | ForEach-Object { $_.IdentityReference.Value } | Where-Object { $_ -notin $sids } | Select-Object -Unique)) {
        & icacls $path /remove "*$sid" /Q
        if ($LASTEXITCODE -ne 0) { throw "icacls could not remove another account from $path. $failure" }
    }
    # A deny rule would keep Docker or the backup task from writing, although the grants look right.
    foreach ($sid in @(Get-Rules $path $true | Where-Object { $_.AccessControlType -eq 'Deny' } | ForEach-Object { $_.IdentityReference.Value } | Select-Object -Unique)) {
        & icacls $path /remove:d "*$sid" /Q
        if ($LASTEXITCODE -ne 0) { throw "icacls could not remove a deny rule from $path. $failure" }
    }
}

# Stop when a file or folder gives access to anyone not listed, or denies anything.
function Assert-Access($item, [string[]]$sids, [string]$failure) {
    foreach ($rule in @(Get-Rules $item.FullName $true)) {
        if ($rule.IdentityReference.Value -notin $sids) { throw "$($item.FullName) still gives access to $($rule.IdentityReference.Value). $failure" }
        if ($rule.AccessControlType -ne 'Allow') { throw "$($item.FullName) still denies access to $($rule.IdentityReference.Value). $failure" }
    }
}

# Stop before any change when this is not the shop's account, so the shop is never locked out of its own files.
if ($clientOnly) {
    if (Test-Path -LiteralPath $configFile) { throw "--client-only is only for a new client folder, and this one is already installed. $notChanged" }
} else {
    if (-not (Test-Path -LiteralPath $configFile -PathType Leaf)) { throw "Client settings do not exist: $configFile. $notChanged" }
    if (-not (Test-Path -LiteralPath $secretsDirectory -PathType Container)) { throw "The secrets folder does not exist: $secretsDirectory. $notChanged" }
    $named = @(Get-Rules $secretsDirectory $false | Where-Object { $_.IdentityReference.Value -eq $accountSid -and $_.AccessControlType -eq 'Allow' })
    if ($named.Count -eq 0) {
        throw "The secrets folder does not name this Windows account ($account), so it may not be the account that installed the shop. Sign in to that account and run ./shop install again. $notChanged"
    }
}

# The client folder: SYSTEM, Administrators and the shop's account. Docker Desktop and the backup task run as the shop's account.
$clientSids = @($accountSid, $systemSid, $administratorsSid)
Set-FolderAccess $dataDirectory $clientSids $notFinished
# Let everything except the secrets and the private keys follow the client folder again.
foreach ($item in @(Get-ChildItem -LiteralPath $dataDirectory -Force)) {
    if ($item.FullName -eq $secretsDirectory -or $item.FullName -eq $httpsDirectory) { continue }
    & icacls $item.FullName /reset /T /Q
    if ($LASTEXITCODE -ne 0) { throw "icacls could not reset the access of $($item.FullName). $notFinished" }
}
if (Test-Path -LiteralPath $httpsDirectory -PathType Container) {
    & icacls $httpsDirectory /reset /Q
    if ($LASTEXITCODE -ne 0) { throw "icacls could not reset the access of $httpsDirectory. $notFinished" }
    foreach ($item in @(Get-ChildItem -LiteralPath $httpsDirectory -Force)) {
        if ($item.FullName -eq $privateDirectory) { continue }
        & icacls $item.FullName /reset /T /Q
        if ($LASTEXITCODE -ne 0) { throw "icacls could not reset the access of $($item.FullName). $notFinished" }
    }
}
foreach ($item in @(Get-Item -LiteralPath $dataDirectory) + @(Get-FollowingItems)) {
    Assert-Access $item $clientSids $notFinished
}
Write-Output "The client folder is limited to SYSTEM, Administrators and $account."
if ($clientOnly) { exit 0 }

# The secrets folder: only the shop's account, and the files inside follow it (#324).
Set-FolderAccess $secretsDirectory @($accountSid) $notFinished
if (@(Get-ChildItem -LiteralPath $secretsDirectory -Force).Count -gt 0) {
    & icacls (Join-Path $secretsDirectory '*') /reset /T /Q
    if ($LASTEXITCODE -ne 0) { throw "icacls could not restore access to the files in $secretsDirectory. $notFinished" }
}
foreach ($item in @(Get-Item -LiteralPath $secretsDirectory) + @(Get-ChildItem -LiteralPath $secretsDirectory -Recurse -Force)) {
    Assert-Access $item @($accountSid) $notFinished
    if (-not $item.PSIsContainer) {
        try {
            [System.IO.File]::Open($item.FullName, 'Open', 'Read', 'ReadWrite, Delete').Dispose()
        } catch {
            throw "$account cannot read $($item.FullName). $notFinished"
        }
    }
}
[System.IO.File]::Open($configFile, 'Open', 'Read', 'ReadWrite, Delete').Dispose()
Write-Output "The secrets folder is limited to $account."
