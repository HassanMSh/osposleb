# Check on Windows who can open the client folder and the secrets after scripts/protect-client.ps1 runs.
# Uses a throwaway folder with throwaway files (#129, #324, #352).
$ErrorActionPreference = 'Stop'

$repoRoot = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
$script = Join-Path $repoRoot 'scripts\protect-client.ps1'
$tempRoot = if ($env:RUNNER_TEMP) { $env:RUNNER_TEMP } else { [System.IO.Path]::GetTempPath() }
$testRoot = Join-Path $tempRoot "ospos-client-folder-$([guid]::NewGuid().ToString('N'))"
$clientDirectory = Join-Path $testRoot 'Client'
$secretsDirectory = Join-Path $clientDirectory 'secrets'
$privateDirectory = Join-Path $clientDirectory 'https\private'
$identity = [System.Security.Principal.WindowsIdentity]::GetCurrent()
$account = $identity.Name
$accountSid = $identity.User.Value
$clientSids = @($accountSid, 'S-1-5-18', 'S-1-5-32-544')

# Stop the test with a readable reason.
function Assert-True([bool]$condition, [string]$message) {
    if (-not $condition) { throw "FAILED: $message" }
}

# Run the script the way ./shop does, and return its exit code and output.
function Invoke-Protect([string[]]$extra) {
    $ErrorActionPreference = 'Continue'
    $output = & powershell.exe -NoProfile -ExecutionPolicy Bypass -File $script --data-directory $clientDirectory @extra 2>&1 | Out-String -Width 4096
    Write-Host $output
    return @{ Code = $LASTEXITCODE; Output = ($output -replace '\s', '') }
}

# Return the SIDs that have access to a file or folder.
function Get-Sids([string]$path) {
    return @((Get-Acl -LiteralPath $path).GetAccessRules($true, $true, [System.Security.Principal.SecurityIdentifier]) |
        ForEach-Object { $_.IdentityReference.Value } | Select-Object -Unique)
}

# Write a throwaway file.
function New-File([string]$path, [string]$text) {
    New-Item -ItemType Directory -Force -Path (Split-Path -Parent $path) | Out-Null
    [System.IO.File]::WriteAllText($path, $text)
}

# Build a client folder that is open to every signed-in user, like C:\OSPOS\Client before #129.
function New-OpenClient([bool]$secretsNameAccount) {
    if (Test-Path -LiteralPath $testRoot) { & icacls $testRoot /reset /T /C /Q | Out-Null; Remove-Item -LiteralPath $testRoot -Recurse -Force }
    New-Item -ItemType Directory -Path $clientDirectory | Out-Null
    & icacls $clientDirectory /grant '*S-1-5-11:(OI)(CI)M' /Q | Out-Null
    New-File (Join-Path $clientDirectory 'ospos.conf') "OSPOS_HTTP_PORT=80`n"
    New-File (Join-Path $clientDirectory 'backups\ospos-backup-1.tar.gz') 'backup'
    New-File (Join-Path $clientDirectory 'rollback\rollback.conf') 'rollback'
    New-File (Join-Path $clientDirectory 'https\ospos-shop-root.crt') 'root certificate'
    # A file someone opened by hand.
    & icacls (Join-Path $clientDirectory 'backups\ospos-backup-1.tar.gz') /grant '*S-1-5-32-545:F' /Q | Out-Null
    New-Item -ItemType Directory -Path $secretsDirectory, $privateDirectory | Out-Null
    $secretsOwner = if ($secretsNameAccount) { $accountSid } else { 'S-1-5-32-544' }
    & icacls $secretsDirectory /inheritance:r /grant:r "*$secretsOwner`:(OI)(CI)F" /Q | Out-Null
    New-File (Join-Path $secretsDirectory 'app.env') 'secret'
    & icacls (Join-Path $secretsDirectory 'app.env') /grant '*S-1-5-32-545:R' /Q | Out-Null
    # A deny rule for the shop account, which would stop the shop from writing its backups.
    & icacls (Join-Path $clientDirectory 'backups') /deny "*$accountSid`:(OI)(CI)(W)" /Q | Out-Null
    & icacls $clientDirectory /deny "*$accountSid`:(DC)" /Q | Out-Null
    & icacls $privateDirectory /inheritance:r /grant:r "*$accountSid`:(OI)(CI)F" /Q | Out-Null
    New-File (Join-Path $privateDirectory 'server\server.key') 'key'
}

try {
    Write-Host '== Another Windows account: refused, and nothing changes'
    New-OpenClient $false
    $before = (Get-Acl -LiteralPath $clientDirectory).Sddl
    $result = Invoke-Protect @()
    Assert-True ($result.Code -ne 0) 'the script did not refuse an account that the secrets folder does not name.'
    Assert-True ($result.Output.Contains('Nothingwaschanged')) 'the refusal does not say that nothing was changed.'
    Assert-True ((Get-Acl -LiteralPath $clientDirectory).Sddl -eq $before) 'the client folder was changed although the script refused.'

    Write-Host '== The shop account: the client folder and the secrets are closed'
    New-OpenClient $true
    $privateBefore = (Get-Acl -LiteralPath (Join-Path $privateDirectory 'server\server.key')).Sddl
    foreach ($round in 1, 2) {
        $result = Invoke-Protect @()
        Assert-True ($result.Code -eq 0) "run $round failed with exit code $($result.Code)."
        Assert-True ((Get-Acl -LiteralPath $clientDirectory).AreAccessRulesProtected) 'the client folder still inherits from its parent.'
        $following = @(Get-Item -LiteralPath $clientDirectory) + @(Get-ChildItem -LiteralPath $clientDirectory -Recurse -Force |
            Where-Object { -not $_.FullName.StartsWith($secretsDirectory) -and -not $_.FullName.StartsWith($privateDirectory) })
        foreach ($item in $following) {
            foreach ($sid in Get-Sids $item.FullName) { Assert-True ($sid -in $clientSids) "$sid has access to $($item.FullName)." }
            Assert-True (@((Get-Acl -LiteralPath $item.FullName).Access | Where-Object { $_.AccessControlType -ne 'Allow' }).Count -eq 0) "$($item.FullName) still has a deny rule."
            if (-not $item.PSIsContainer) { [System.IO.File]::Open($item.FullName, 'Open', 'ReadWrite', 'ReadWrite').Dispose() }
        }
        foreach ($item in @(Get-Item -LiteralPath $secretsDirectory) + @(Get-ChildItem -LiteralPath $secretsDirectory -Recurse -Force)) {
            foreach ($sid in Get-Sids $item.FullName) { Assert-True ($sid -eq $accountSid) "$sid has access to $($item.FullName)." }
        }
        [System.IO.File]::OpenRead((Join-Path $secretsDirectory 'app.env')).Dispose()
        Assert-True ((Get-Acl -LiteralPath (Join-Path $privateDirectory 'server\server.key')).Sddl -eq $privateBefore) 'the private key access was changed.'
        [System.IO.File]::OpenRead((Join-Path $privateDirectory 'server\server.key')).Dispose()
    }

    Write-Host '== A new client folder during setup'
    if (Test-Path -LiteralPath $testRoot) { & icacls $testRoot /reset /T /C /Q | Out-Null; Remove-Item -LiteralPath $testRoot -Recurse -Force }
    New-Item -ItemType Directory -Path (Join-Path $clientDirectory '.shop-command.lock') | Out-Null
    & icacls $clientDirectory /grant '*S-1-5-11:(OI)(CI)M' /Q | Out-Null
    $result = Invoke-Protect @('--client-only')
    Assert-True ($result.Code -eq 0) "--client-only failed with exit code $($result.Code)."
    foreach ($sid in Get-Sids (Join-Path $clientDirectory '.shop-command.lock')) { Assert-True ($sid -in $clientSids) "$sid has access to the lock folder." }
    New-File (Join-Path $clientDirectory 'ospos.conf') "OSPOS_HTTP_PORT=80`n"
    $result = Invoke-Protect @('--client-only')
    Assert-True ($result.Code -ne 0) '--client-only ran on an installed client folder.'

    Write-Host 'Windows client folder tests passed'
} finally {
    if (Test-Path -LiteralPath $testRoot) {
        & icacls $testRoot /reset /T /C /Q | Out-Null
        Remove-Item -LiteralPath $testRoot -Recurse -Force -ErrorAction Continue
    }
}
