$ErrorActionPreference = 'Stop'
$distribution = $env:BLOOM_WSL_DISTRO
if ($null -eq $distribution) { $distribution = 'Ubuntu-24.04' }
if ($distribution -cnotmatch '\A[A-Za-z0-9][A-Za-z0-9._-]{0,63}\z') {
    throw 'Invalid BLOOM_WSL_DISTRO. Use a WSL distribution name such as Ubuntu-24.04.'
}
Push-Location (Join-Path $PSScriptRoot '../..')
try {
    & wsl.exe -d $distribution --exec bash tools/integration/run.sh @args
    exit $LASTEXITCODE
} finally {
    Pop-Location
}
