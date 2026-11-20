param([string] $PhpBinary = 'php')
$ErrorActionPreference = 'Stop'
$root = Split-Path $PSScriptRoot -Parent
$original = $env:PHASE4_MYSQL_CONFIG
$env:PHASE4_MYSQL_CONFIG = Join-Path $root '.phase4/connections.json'
Push-Location $root
try {
    & $PhpBinary -d extension=zip vendor/bin/phpunit -c ci/phpunit-phase4.xml --no-coverage
    $code = $LASTEXITCODE
} finally {
    Pop-Location
    $env:PHASE4_MYSQL_CONFIG = $original
}
exit $code
