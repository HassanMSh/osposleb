$ErrorActionPreference = 'Stop'

if ($args.Count -ne 1 -or $args[0] -notin @('close', 'open')) { exit 2 }
$mode = [string]$args[0]
$target = if ($mode -eq 'close') { 'run-request' } else { 'open-request' }
$repoRoot = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
$bashPath = $null

foreach ($registryPath in @('HKLM:\SOFTWARE\GitForWindows', 'HKCU:\SOFTWARE\GitForWindows')) {
    try {
        $installPath = (Get-ItemProperty -LiteralPath $registryPath -Name InstallPath -ErrorAction Stop).InstallPath
        if ($installPath) {
            $candidate = Join-Path $installPath 'bin\bash.exe'
            if (Test-Path -LiteralPath $candidate -PathType Leaf) {
                $bashPath = $candidate
                break
            }
        }
    } catch {
    }
}

if (-not $bashPath) {
    $candidate = 'C:\Program Files\Git\bin\bash.exe'
    if (Test-Path -LiteralPath $candidate -PathType Leaf) { $bashPath = $candidate }
}
if (-not $bashPath) { exit 3 }

$status = 1
Push-Location -LiteralPath $repoRoot
try {
    & $bashPath './shop' "$target"
    $status = $LASTEXITCODE
} catch {
    $status = 1
} finally {
    Pop-Location
}
exit $status
