param([string] $PhpBinary = 'php', [switch] $RunTests)
$ErrorActionPreference = 'Stop'
$root = Split-Path $PSScriptRoot -Parent
$connection = Get-Content -LiteralPath (Join-Path $root '.phase1/connection.json') -Raw | ConvertFrom-Json
$settings = @{
    APP_ENV = 'testing'; APP_DEBUG = 'false'; APP_KEY = 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA='
    DB_CONNECTION = 'mysql'; DB_HOST = $connection.host; DB_PORT = $connection.port
    DB_DATABASE = $connection.database; DB_USERNAME = $connection.username; DB_PASSWORD = $connection.password
    RETAIL_DISPOSABLE_DB = $connection.database
    ONLINE_STORE_DISPOSABLE_DB = 'true'; ONLINE_STORE_DISPOSABLE_DB_NAME = $connection.database
    CACHE_DRIVER = 'array'; SESSION_DRIVER = 'array'; MAIL_MAILER = 'array'; QUEUE_CONNECTION = 'sync'
    LOG_CHANNEL = 'single'; PLATFORM_MODE = 'legacy'
    SECURITY_CENTER_GEOLOCATION_ENABLED = 'false'; BROADCAST_DRIVER = 'null'
}
$original = @{}
foreach ($key in $settings.Keys) {
    $original[$key] = [Environment]::GetEnvironmentVariable($key, 'Process')
    [Environment]::SetEnvironmentVariable($key, $settings[$key], 'Process')
}
Push-Location $root
try {
    & $PhpBinary -d extension=zip ci/phase1-audit.php
    $code = $LASTEXITCODE
    if ($code -eq 0 -and $RunTests) {
        & $PhpBinary -d extension=zip vendor/bin/phpunit -c ci/phpunit-phase1.xml --no-coverage
        $code = $LASTEXITCODE
    }
} finally {
    Pop-Location
    foreach ($key in $settings.Keys) {
        [Environment]::SetEnvironmentVariable($key, $original[$key], 'Process')
    }
}
exit $code
