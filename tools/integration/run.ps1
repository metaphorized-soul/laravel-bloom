$ErrorActionPreference = 'Stop'
Push-Location (Join-Path $PSScriptRoot '../..')
try {
    & wsl.exe -d Ubuntu-24.04 --exec bash tools/integration/run.sh @args
    exit $LASTEXITCODE
} finally {
    Pop-Location
}
