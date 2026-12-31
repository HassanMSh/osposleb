# Check on Windows who can open the shop's HTTPS files after scripts/certificate.ps1 runs.
# Uses a throwaway folder and throwaway keys. A small script stands in for Docker and runs the
# real container script with the Bash and OpenSSL that come with Git for Windows.
$ErrorActionPreference = 'Stop'

$repoRoot = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
$gitRoot = Split-Path -Parent (Split-Path -Parent (Get-Command git.exe).Source)
$bash = Join-Path $gitRoot 'usr\bin\bash.exe'
$tempRoot = if ($env:RUNNER_TEMP) { $env:RUNNER_TEMP } else { [System.IO.Path]::GetTempPath() }
$testRoot = Join-Path $tempRoot "ospos-certificate-$([guid]::NewGuid().ToString('N'))"
$clientDirectory = Join-Path $testRoot 'Client'
$privateDirectory = Join-Path $clientDirectory 'https\private'
$binDirectory = Join-Path $testRoot 'bin'
$dockerLog = Join-Path $testRoot 'docker.log'
$account = [System.Security.Principal.WindowsIdentity]::GetCurrent().Name
$realIcacls = (Get-Command icacls.exe).Source
$originalPath = $env:PATH

# Stop the test with a readable reason.
function Assert-True([bool]$condition, [string]$message) {
    if (-not $condition) { throw "FAILED: $message" }
}

# Write a script file with Unix line endings, which Bash needs and cmd accepts.
function Write-Script([string]$path, [string]$text) {
    [System.IO.File]::WriteAllText($path, $text.Replace("`r", ''))
}

# Check that a new private folder is closed from the moment it exists, before any icacls command runs.
function Assert-NewFolderIsClosed {
    Assert-StopsSafely "@exit /b 5`r`n" 'icacls could not protect'
    Assert-PrivateAccess
}

# Run the certificate command the way ./shop does, and return its exit code and output.
function Invoke-Certificate([string]$ip) {
    $ErrorActionPreference = 'Continue'
    Remove-Item -LiteralPath $dockerLog -ErrorAction SilentlyContinue
    $output = & powershell.exe -NoProfile -ExecutionPolicy Bypass -File (Join-Path $repoRoot 'scripts\certificate.ps1') `
        --data-directory $clientDirectory --ip $ip 2>&1 | Out-String -Width 4096
    $result = @{ Code = $LASTEXITCODE; Output = $output; Docker = (Test-Path -LiteralPath $dockerLog) }
    Write-Host $output
    return $result
}

# Run the certificate command and require success.
function Assert-CertificateWorks([string]$ip, [string]$expected) {
    $result = Invoke-Certificate $ip
    Assert-True ($result.Code -eq 0) "the command failed with exit code $($result.Code)."
    Assert-True ($result.Output.Contains($expected)) "the output does not say: $expected"
}

# Read the hashes of the private files by their path inside the private folder.
function Get-PrivateHashes {
    $hashes = @{}
    foreach ($file in @(Get-ChildItem -LiteralPath $privateDirectory -Recurse -Force -File)) {
        $hashes[$file.FullName.Substring($privateDirectory.Length + 1)] = (Get-FileHash -LiteralPath $file.FullName -Algorithm SHA256).Hash
    }
    return $hashes
}

# Require the same keys and root certificate, and optionally the same server certificate.
function Assert-SameFiles($before, $after, [bool]$sameServerCertificate) {
    $names = @('root\root.key', 'root\root.crt', 'server\server.key')
    if ($sameServerCertificate) { $names += 'server\server.crt' }
    foreach ($name in $names) {
        Assert-True ($null -ne $before[$name] -and $before[$name] -eq $after[$name]) "$name was changed."
    }
}

# Require full access for the shop account, and no access for anyone else, on the folder and everything in it.
function Assert-PrivateAccess {
    Assert-True ((Get-Acl -LiteralPath $privateDirectory).AreAccessRulesProtected) 'the private folder inherits access from the client folder.'
    $items = @(Get-Item -LiteralPath $privateDirectory) + @(Get-ChildItem -LiteralPath $privateDirectory -Recurse -Force)
    foreach ($item in $items) {
        $rules = @((Get-Acl -LiteralPath $item.FullName).Access)
        Assert-True ($rules.Count -gt 0) "nobody has access to $($item.FullName)."
        foreach ($rule in $rules) {
            Assert-True ($rule.IdentityReference.Value -eq $account) "$($rule.IdentityReference) has access to $($item.FullName)."
            Assert-True ($rule.AccessControlType -eq 'Allow' -and $rule.FileSystemRights -eq 'FullControl') "$account does not have full access to $($item.FullName)."
        }
        if (-not $item.PSIsContainer) { [System.IO.File]::OpenRead($item.FullName).Dispose() }
    }
}

# Lock the files with the command that certificate.ps1 used before issue #321.
function Lock-PrivateFiles {
    & $realIcacls $privateDirectory /inheritance:r /grant:r "$account`:(OI)(CI)F" /T /C
    Write-Host "The old command ended with exit code $LASTEXITCODE. Access after it:"
    & $realIcacls $privateDirectory /T
    foreach ($name in @('root\root.key', 'root\root.crt', 'server\server.key', 'server\server.crt')) {
        $locked = $false
        try { [System.IO.File]::OpenRead((Join-Path $privateDirectory $name)).Dispose() } catch { $locked = $true }
        Assert-True $locked "the old command was expected to lock $name, so this test no longer shows the problem."
    }
}

# Put a fake icacls first in PATH, run the command, and require a clear stop before Docker.
function Assert-StopsSafely([string]$fakeIcacls, [string]$expected) {
    $fake = Join-Path $binDirectory 'icacls.cmd'
    Write-Script $fake $fakeIcacls
    try { $result = Invoke-Certificate '192.168.50.99' } finally { Remove-Item -LiteralPath $fake }
    # PowerShell wraps long error messages, so compare them without spaces and line breaks.
    $text = $result.Output -replace '\s', ''
    Assert-True ($result.Code -ne 0) 'the command did not report the failure.'
    Assert-True ($text.Contains(($expected -replace '\s', ''))) "the output does not say: $expected"
    Assert-True ($text.Contains('nokeywasreplaced')) 'the output does not say that no key was replaced.'
    Assert-True (-not $result.Docker) 'the certificate step ran although access was not set.'
}

try {
    New-Item -ItemType Directory -Path $clientDirectory, $binDirectory | Out-Null
    Write-Script (Join-Path $clientDirectory 'ospos.conf') "OSPOS_NETWORK_IP='192.168.50.10'`n"
    # The real client folder is open to every signed-in user (#129), so a private folder that inherits would show.
    & $realIcacls $clientDirectory /grant '*S-1-5-11:(OI)(CI)M' /Q
    Assert-True ($LASTEXITCODE -eq 0) 'the throwaway client folder could not be prepared.'
    Write-Script (Join-Path $binDirectory 'docker.cmd') "@`"$bash`" `"%~dp0docker.sh`" %*`r`n"
    Write-Script (Join-Path $binDirectory 'docker.sh') @'
set -euo pipefail
export PATH="/usr/bin:$PATH" MSYS_NO_PATHCONV=1
printf 'run\n' > "$(dirname -- "$(cygpath -u "$0")")/../docker.log"
while [[ $1 != mariadb:* ]]; do
    case $1 in
        type=bind,source=*,target=/work,readonly) work=${1#type=bind,source=}; work=$(cygpath -u "${work%,target=*}") ;;
        type=bind,source=*,target=/client-parent) parent=${1#type=bind,source=}; parent=$(cygpath -u "${parent%,target=*}") ;;
    esac
    shift
done
shift
script=$work/${1#/work/}
shift
arguments=()
for argument in "$@"; do arguments+=("${argument/#\/client-parent/$parent}"); done
bash "$script" "${arguments[@]}"
'@
    $env:PATH = "$binDirectory;$originalPath"

    Write-Host '== A new private folder'
    Assert-NewFolderIsClosed

    Write-Host '== First run'
    Assert-CertificateWorks '192.168.50.10' 'Created or renewed the HTTPS certificate'
    Assert-PrivateAccess
    $first = Get-PrivateHashes

    Write-Host '== Second run'
    Assert-CertificateWorks '192.168.50.10' 'no certificate files were changed'
    Assert-PrivateAccess
    Assert-SameFiles $first (Get-PrivateHashes) $true

    Write-Host '== A run that renews the certificate'
    Assert-CertificateWorks '192.168.50.11' 'Created or renewed the HTTPS certificate'
    Assert-PrivateAccess
    $renewed = Get-PrivateHashes
    Assert-SameFiles $first $renewed $false
    Assert-True ($first['server\server.crt'] -ne $renewed['server\server.crt']) 'the server certificate was not renewed.'

    Write-Host '== Files already locked by the old command'
    Lock-PrivateFiles
    Assert-StopsSafely "@exit /b 5`r`n" 'icacls could not protect'
    Assert-StopsSafely "@echo %* | %SystemRoot%\System32\find.exe `"/reset`" >nul && exit /b 5`r`n@`"$realIcacls`" %*`r`n" 'icacls could not restore access'
    Assert-StopsSafely "@exit /b 0`r`n" 'still cannot read'
    Assert-CertificateWorks '192.168.50.11' 'no certificate files were changed'
    Assert-PrivateAccess
    Assert-SameFiles $renewed (Get-PrivateHashes) $true

    Write-Host '== Locked files and a renewal in one run'
    Lock-PrivateFiles
    Assert-CertificateWorks '192.168.50.12' 'Created or renewed the HTTPS certificate'
    Assert-PrivateAccess
    $repaired = Get-PrivateHashes
    Assert-SameFiles $first $repaired $false

    Write-Host '== A failure while the shop has a working certificate'
    Assert-StopsSafely "@exit /b 5`r`n" 'icacls could not protect'
    Assert-StopsSafely "@echo %* | %SystemRoot%\System32\find.exe `"/reset`" >nul && exit /b 5`r`n@`"$realIcacls`" %*`r`n" 'icacls could not restore access'
    Assert-PrivateAccess
    Assert-SameFiles $repaired (Get-PrivateHashes) $true

    Write-Host '== Access given to others on the private folder or a file is taken away'
    & $realIcacls (Join-Path $privateDirectory 'server\server.key') /grant '*S-1-5-32-545:R' /Q
    & $realIcacls $privateDirectory /grant '*S-1-5-11:(OI)(CI)R' /Q
    Assert-StopsSafely "@echo %* | %SystemRoot%\System32\find.exe `"/remove`" >nul && exit /b 5`r`n@`"$realIcacls`" %*`r`n" 'icacls could not remove another account'
    Assert-CertificateWorks '192.168.50.12' 'no certificate files were changed'
    Assert-PrivateAccess

    Write-Host 'Windows certificate tests passed'
} finally {
    $env:PATH = $originalPath
    if (Test-Path -LiteralPath $testRoot) {
        # Files left locked by a failed test cannot be deleted until they follow the folder again.
        & $realIcacls $testRoot /reset /T /C /Q | Out-Null
        Remove-Item -LiteralPath $testRoot -Recurse -Force -ErrorAction Continue
    }
}
