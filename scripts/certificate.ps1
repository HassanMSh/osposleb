$ErrorActionPreference = 'Stop'

$repoRoot = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
$dataArg = $null
$ip = $null
$httpsPort = '443'

# Print the Windows certificate command help.
function Show-Help {
    @'
Usage: scripts/certificate.ps1 --data-directory <directory> --ip <private IPv4> [--https-port <port>]

Create or renew the shop HTTPS certificate. Copy only ospos-shop-root.crt to other PCs.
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
        '--ip' {
            if ($index + 1 -ge $args.Count) { throw '--ip needs an IPv4 address.' }
            if ($null -ne $ip) { throw '--ip was given more than once.' }
            $ip = $args[++$index]
        }
        '--https-port' {
            if ($index + 1 -ge $args.Count) { throw '--https-port needs a port.' }
            $httpsPort = $args[++$index]
        }
        default { throw "Unknown option: $($args[$index])" }
    }
}

if ($null -eq $dataArg) { throw '--data-directory is required.' }
if ($null -eq $ip) { throw '--ip is required.' }
$dataDirectory = [System.IO.Path]::GetFullPath($dataArg).TrimEnd('\', '/')
if (-not (Test-Path -LiteralPath (Join-Path $dataDirectory 'ospos.conf') -PathType Leaf)) {
    throw "Client settings do not exist: $(Join-Path $dataDirectory 'ospos.conf')"
}
$dataParent = [System.IO.Path]::GetDirectoryName($dataDirectory)
$dataName = [System.IO.Path]::GetFileName($dataDirectory)

$httpsDirectory = Join-Path $dataDirectory 'https'
$privateDirectory = Join-Path $httpsDirectory 'private'
New-Item -ItemType Directory -Force -Path $privateDirectory | Out-Null
$driveRoot = [System.IO.Path]::GetPathRoot($dataDirectory)
$volume = Get-Volume -DriveLetter $driveRoot.Substring(0, 1) -ErrorAction Stop
if ($null -eq $volume -or $volume.FileSystem -ne 'NTFS') {
    throw 'The HTTPS private folder must be on NTFS so its access can be protected.'
}
$account = [System.Security.Principal.WindowsIdentity]::GetCurrent().Name
& icacls $privateDirectory /inheritance:r /grant:r "$account`:(OI)(CI)F" /T /C
if ($LASTEXITCODE -ne 0) { throw "icacls could not protect $privateDirectory." }

$dockerArgs = @(
    'run', '--rm', '--network', 'none',
    '--mount', "type=bind,source=$repoRoot,target=/work,readonly",
    '--mount', "type=bind,source=$dataParent,target=/client-parent",
    '--entrypoint', 'bash', 'mariadb:10.5',
    '/work/scripts/container/certificate.sh',
    '--data-directory', "/client-parent/$dataName",
    '--host-data-directory', $dataDirectory,
    '--platform', 'windows', '--ip', $ip, '--https-port', $httpsPort
)
& docker @dockerArgs
if ($LASTEXITCODE -ne 0) { throw "Docker certificate setup failed with exit code $LASTEXITCODE." }
