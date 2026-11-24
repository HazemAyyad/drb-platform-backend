<?php

declare(strict_types=1);

// Operator-only, outside public_html. Never invokes the infrastructure allocator,
// DatabaseSeeder, migrate:fresh, a worker, scheduler, or existing app credentials.
ini_set('display_errors', '0');
ini_set('log_errors', '0');
umask(0077);
const STAGING_PRIVATE = '/home/u227071417/retail-platform-staging';
const STAGING_DOMAIN = 'retail-platform.dr-bike.shop';
const STAGING_DATABASES = [
    'central' => 'u227071417_rp_central',
    'doctor_bike_preview' => 'u227071417_rp_bike',
    'altamayoz_preview' => 'u227071417_rp_tamayoz',
];
const STAGING_STORES = [
    'doctor_bike_preview' => ['id' => '11111111-1111-4111-8111-111111111111',
        'slug' => 'store-a', 'name' => 'Doctor Bike Preview'],
    'altamayoz_preview' => ['id' => '33333333-3333-4333-8333-333333333333',
        'slug' => 'altamayoz', 'name' => 'التميّز للاستيراد والتوزيع — تجريبي'],
];

function stagingAssert(bool $condition, string $code): void
{
    if (! $condition) {
        throw new RuntimeException($code);
    }
}

function stagingNew(string $path, string $contents): void
{
    stagingAssert(! is_link($path), 'linked_private_file');
    $stream = fopen($path, 'x');
    stagingAssert(is_resource($stream), 'private_file_already_exists');
    try {
        stagingAssert(fwrite($stream, $contents) === strlen($contents), 'private_write_incomplete');
        fflush($stream);
    } finally {
        fclose($stream);
    }
    chmod($path, 0600);
}

function stagingEnvQuote(string $value): string
{
    stagingAssert(! preg_match('/[\x00\r\n]/', $value), 'invalid_env_value');

    return '"'.str_replace(['\\', '"', '$'], ['\\\\', '\\"', '\\$'], $value).'"';
}

function stagingReport(array $data): void
{
    fwrite(STDOUT, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL);
}

function stagingUuid(): string
{
    $data = random_bytes(16);
    $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
    $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
    $hex = bin2hex($data);

    return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.substr($hex, 12, 4).'-'.substr($hex, 16, 4).'-'.substr($hex, 20);
}

// Library mode permits pure guard/quoting checks without application or DB boot.
if (defined('STAGING_GUARDS_ONLY')) {
    return;
}

$step = $argv[1] ?? '';
$migrationName = null;
ob_start();
try {
    stagingAssert(in_array($step, ['claim', 'central', 'tenants', 'catalog', 'activate'], true), 'invalid_step');
    $input = json_decode(stream_get_contents(STDIN), true, 24, JSON_THROW_ON_ERROR);
    stagingAssert(($input['profiles']['domain'] ?? null) === STAGING_DOMAIN, 'domain_mismatch');
    $release = $input['release']['private_release'] ?? '';
    stagingAssert(is_string($release) && preg_match('~^'.preg_quote(STAGING_PRIVATE, '~').'/releases/[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}-[a-f0-9]{8}$~D', $release) === 1
        && realpath($release) === $release, 'release_path_mismatch');
    $scope = json_decode(file_get_contents(STAGING_PRIVATE.'/scope.json'), true, 8, JSON_THROW_ON_ERROR);
    stagingAssert($scope === ['schema' => 1, 'domain' => STAGING_DOMAIN,
        'public_root' => '/home/u227071417/domains/dr-bike.shop/public_html/retail-platform'], 'private_scope_mismatch');
    $savedRelease = json_decode(file_get_contents($release.'/staging-release.json'), true, 8, JSON_THROW_ON_ERROR);
    stagingAssert($savedRelease === $input['release'], 'release_manifest_mismatch');
    stagingAssert(! is_file(STAGING_PRIVATE.'/shared/active-release.json'), 'application_must_stay_gated');
    $connections = [];
    foreach (STAGING_DATABASES as $role => $name) {
        $profile = $input['profiles'][$role] ?? [];
        stagingAssert(($profile['database'] ?? null) === $name && ($profile['username'] ?? null) === $name
            && ($profile['host'] ?? null) === 'localhost' && ($profile['port'] ?? null) === 3306
            && is_string($profile['password'] ?? null) && $profile['password'] !== '', 'database_scope_mismatch');
        $pdo = new PDO('mysql:host=localhost;port=3306;dbname='.$name.';charset=utf8mb4', $name, $profile['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 15, PDO::ATTR_EMULATE_PREPARES => false]);
        stagingAssert($pdo->query('SELECT DATABASE()')->fetchColumn() === $name, 'selected_database_mismatch');
        $connections[$role] = $pdo;
    }
    $claimPath = STAGING_PRIVATE.'/shared/database-claim.json';
    $claim = is_file($claimPath) ? json_decode(file_get_contents($claimPath), true, 16, JSON_THROW_ON_ERROR) : null;
    if ($claim === null) {
        stagingAssert($step === 'claim', 'claim_required');
        // Every selected schema is inspected before the FIRST DDL anywhere.
        foreach ($connections as $pdo) {
            stagingAssert($pdo->query('SHOW FULL TABLES')->fetchAll() === [], 'unclaimed_nonempty_schema');
        }
        $claim = ['schema' => 1, 'domain' => STAGING_DOMAIN, 'created_at' => gmdate('c'),
            'source_revision' => $savedRelease['source_revision'], 'databases' => []];
        foreach (STAGING_DATABASES as $role => $name) {
            $claim['databases'][$role] = ['database' => $name, 'username' => $name,
                'resource_uuid' => stagingUuid(), 'store_uuid' => STAGING_STORES[$role]['id'] ?? stagingUuid()];
        }
        stagingNew($claimPath, json_encode($claim, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    }
    // A database claim survives later releases; its initial revision is provenance,
    // while every invocation independently validates the current release manifest.
    stagingAssert(($claim['schema'] ?? null) === 1 && ($claim['domain'] ?? null) === STAGING_DOMAIN
        && preg_match('/^[a-f0-9]{40}$/D', $claim['source_revision'] ?? '') === 1, 'claim_scope_mismatch');
    // Validate ALL existing claims before any DDL/resumption.
    foreach ($connections as $role => $pdo) {
        $identity = $claim['databases'][$role] ?? [];
        stagingAssert(($identity['database'] ?? null) === STAGING_DATABASES[$role]
            && ($identity['username'] ?? null) === STAGING_DATABASES[$role]
            && preg_match('/^[a-f0-9-]{36}$/D', $identity['resource_uuid'] ?? '') === 1
            && preg_match('/^[a-f0-9-]{36}$/D', $identity['store_uuid'] ?? '') === 1
            && (! isset(STAGING_STORES[$role]) || $identity['store_uuid'] === STAGING_STORES[$role]['id']), 'claim_identity_mismatch');
        $tables = $pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_COLUMN);
        if ($tables !== []) {
            stagingAssert(in_array('_retail_platform_identity', $tables, true), 'unclaimed_nonempty_schema');
            $rows = $pdo->query('SELECT resource_uuid, store_uuid FROM _retail_platform_identity')->fetchAll(PDO::FETCH_ASSOC);
            stagingAssert($rows === [['resource_uuid' => $identity['resource_uuid'], 'store_uuid' => $identity['store_uuid']]], 'database_identity_mismatch');
        } else {
            stagingAssert($step === 'claim', 'missing_database_identity');
        }
    }
    if ($step === 'claim') {
        foreach ($connections as $role => $pdo) {
            if ($pdo->query('SHOW FULL TABLES')->fetchAll() === []) {
                $pdo->exec('CREATE TABLE _retail_platform_identity (resource_uuid CHAR(36) PRIMARY KEY, store_uuid CHAR(36) NOT NULL) ENGINE=InnoDB');
                $statement = $pdo->prepare('INSERT INTO _retail_platform_identity (resource_uuid, store_uuid) VALUES (?, ?)');
                $statement->execute([$claim['databases'][$role]['resource_uuid'], $claim['databases'][$role]['store_uuid']]);
            }
            stagingReport(['step' => 'claim', 'role' => $role, 'database' => STAGING_DATABASES[$role], 'identity_verified' => true]);
        }
    }
    $connections = [];
    require $release.'/vendor/autoload.php';
    $keyPath = STAGING_PRIVATE.'/shared/application-key.txt';
    if (! is_file($keyPath)) {
        stagingAssert($step === 'claim', 'application_key_missing');
        stagingNew($keyPath, 'base64:'.base64_encode(random_bytes(32)));
    }
    $key = file_get_contents($keyPath);
    stagingAssert(preg_match('~^base64:[A-Za-z0-9+/]{43}=$~D', $key) === 1, 'invalid_application_key');
    $central = $input['profiles']['central'];
    $environment = ['APP_NAME' => 'retail-platform', 'APP_ENV' => 'staging', 'APP_DEBUG' => 'false',
        'APP_URL' => 'https://'.STAGING_DOMAIN, 'APP_KEY' => $key, 'PLATFORM_MODE' => 'platform',
        'PLATFORM_DB_DRIVER' => 'mysql', 'PLATFORM_DB_HOST' => 'localhost', 'PLATFORM_DB_PORT' => '3306',
        'PLATFORM_DB_DATABASE' => $central['database'], 'PLATFORM_DB_USERNAME' => $central['username'],
        'PLATFORM_DB_PASSWORD' => $central['password'], 'DB_CONNECTION' => 'mysql',
        'DB_DATABASE' => 'retail_unscoped_forbidden', 'DB_USERNAME' => '', 'DB_PASSWORD' => '',
        'DATABASE_URL' => '', 'CACHE_DRIVER' => 'file', 'SESSION_DRIVER' => 'file',
        'SESSION_COOKIE' => 'retail_platform_staging_session', 'SESSION_SECURE_COOKIE' => 'true',
        'QUEUE_CONNECTION' => 'database', 'BROADCAST_DRIVER' => 'log', 'MAIL_MAILER' => 'array',
        'FILESYSTEM_DISK' => 'local', 'LOG_CHANNEL' => 'single', 'LOG_LEVEL' => 'warning',
        'TENANT_OPERATIONS_ENABLED' => 'false', 'TENANT_PROVISIONER_USERNAME' => '',
        'FIREBASE_CREDENTIALS' => '', 'STORE_PASSWORD_RESET_EXPOSE_OTP' => 'false',
        'SECURITY_CENTER_GEOLOCATION_ENABLED' => 'false', 'STORE_ANDROID_PACKAGE' => '', 'STORE_IOS_BUNDLE_ID' => ''];
    // Only the audited Phase 8 APIs are enabled on this synthetic staging site.
    foreach (['READ', 'ENGAGEMENT', 'HOME', 'NOTIFICATIONS', 'ACCOUNT', 'INFORMATION', 'REVIEWS',
        'RELATED', 'AUTH', 'WHOLESALE', 'COLLECTIONS', 'ORDERS', 'CHECKOUT', 'SHIPPING',
        'SUPPORT', 'IMAGES', 'VIDEO', 'STARTUP', 'PROFILE', 'RECOVERY', 'COUPONS', 'CANCELLATION', 'LINKS'] as $feature) {
        $environment['PLATFORM_STOREFRONT_'.$feature.'_ENABLED'] = 'true';
    }
    $environment['PLATFORM_STORE_APP_REQUESTS_ENABLED'] = 'true';
    $envText = "# New isolated staging configuration. No inherited production env.\n";
    foreach ($environment as $name => $value) {
        $envText .= $name.'='.stagingEnvQuote($value)."\n";
    }
    stagingAssert(Dotenv\Dotenv::parse($envText) === $environment, 'env_roundtrip_failed');
    $envPath = $release.'/.env';
    if (is_file($envPath)) {
        stagingAssert(hash_equals(hash('sha256', $envText), hash_file('sha256', $envPath)), 'existing_env_mismatch');
    } else {
        stagingAssert($step === 'claim', 'env_missing');
        stagingNew($envPath, $envText);
    }
    if ($step === 'claim') {
        stagingReport(['step' => 'claim', 'complete' => true, 'framework_booted' => false, 'application_active' => false]);
    } else {
        // The operator environment must match the new file even on shared SSH hosts.
        foreach ($environment as $name => $value) {
            unset($_SERVER[$name], $_ENV[$name]);
            putenv($name);
        }
        chdir($release);
        $app = require $release.'/bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        stagingAssert(config('platform.mode') === 'platform' && config('app.debug') === false
            && config('database.connections.platform.database') === STAGING_DATABASES['central']
            && config('database.connections.mysql.username') === '', 'runtime_scope_mismatch');
        // Fail immediately if an integration somehow attempts an outbound HTTP call.
        Illuminate\Support\Facades\Http::preventStrayRequests();
        $app['events']->listen(Illuminate\Database\Events\MigrationStarted::class, function ($event) use (&$migrationName): void {
            $migrationName = $event->name;
        });
        if ($step === 'central') {
            stagingAssert(Illuminate\Support\Facades\Artisan::call('platform:migrate', ['--force' => true]) === 0, 'central_migration_failed');
            stagingReport(['step' => 'central', 'complete' => true,
                'migration_count' => Illuminate\Support\Facades\DB::connection('platform')->table('migrations')->count(),
                'application_active' => false]);
        } elseif ($step === 'tenants') {
            require __DIR__.'/initialize_tenants.php';
        } elseif ($step === 'catalog') {
            require __DIR__.'/seed_preview.php';
        } else {
            require __DIR__.'/activate_preview.php';
        }
    }
    ob_end_clean();
} catch (Throwable $error) {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    $state = (string) $error->getCode();
    stagingReport(['step' => $step, 'error' => 'staging_bootstrap_failed', 'type' => get_class($error),
        'file' => basename($error->getFile()), 'line' => $error->getLine(),
        'vendor_code' => $error instanceof PDOException ? ($error->errorInfo[1] ?? null) : null,
        'migration' => $migrationName, 'sqlstate' => preg_match('/^[A-Z0-9]{5}$/', $state) ? $state : null,
        'guard' => $error instanceof RuntimeException && preg_match('/^[a-z_]{1,70}$/D', $error->getMessage()) ? $error->getMessage() : null]);
    exit(2);
}
