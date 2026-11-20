param([string] $PhpBinary = 'php')
$ErrorActionPreference = 'Stop'
$root = Split-Path $PSScriptRoot -Parent
$original = $env:PHASE3_MYSQL_CONFIG
$env:PHASE3_MYSQL_CONFIG = Join-Path $root '.phase3/connections.json'
Push-Location $root
try {
    & $PhpBinary -d extension=zip vendor/bin/phpunit -c ci/phpunit-phase3.xml --no-coverage
    $code = $LASTEXITCODE
} finally {
    Pop-Location
    $env:PHASE3_MYSQL_CONFIG = $original
}
exit $code
