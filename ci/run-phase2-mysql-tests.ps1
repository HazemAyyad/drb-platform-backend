param([string] $PhpBinary = 'php')
$ErrorActionPreference = 'Stop'
$root = Split-Path $PSScriptRoot -Parent
$connection = Get-Content -LiteralPath (Join-Path $root '.phase2/connection.json') -Raw | ConvertFrom-Json
$settings = @{
    PHASE2_PLATFORM_MYSQL = 'true'; RETAIL_PLATFORM_DISPOSABLE_DB = $connection.database
    PLATFORM_DB_DRIVER = 'mysql'; PLATFORM_DB_HOST = $connection.host; PLATFORM_DB_PORT = $connection.port
    PLATFORM_DB_DATABASE = $connection.database; PLATFORM_DB_USERNAME = $connection.username; PLATFORM_DB_PASSWORD = $connection.password
}
$original = @{}
foreach ($key in $settings.Keys) {
    $original[$key] = [Environment]::GetEnvironmentVariable($key, 'Process')
    [Environment]::SetEnvironmentVariable($key, $settings[$key], 'Process')
}
Push-Location $root
try {
    & $PhpBinary -d extension=zip vendor/bin/phpunit -c ci/phpunit-phase2.xml --no-coverage
    $code = $LASTEXITCODE
} finally {
    Pop-Location
    foreach ($key in $settings.Keys) {
        [Environment]::SetEnvironmentVariable($key, $original[$key], 'Process')
    }
}
exit $code
