<?php

declare(strict_types=1);
use App\Tenancy\Runtime\IntegrationConnections;
use App\Tenancy\Runtime\PushRegistry;
use App\Tenancy\Runtime\TaskRuns;
use App\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// Private staging operator. No original app paths, local DB or global workers.
ini_set('display_errors', '0');
ini_set('log_errors', '0');
umask(0077);
ob_start();

const RP_PRIVATE = '/home/u227071417/retail-platform-staging';
const RP_DOMAIN = 'retail-platform.dr-bike.shop';
const RP_CENTRAL = 'u227071417_rp_central';
const RP_MIGRATION = '2026_11_24_220000_create_platform_runtime';
const RP_STORES = ['11111111-1111-4111-8111-111111111111', '33333333-3333-4333-8333-333333333333'];

function rpAssert(bool $valid, string $code): void
{
    if (! $valid) {
        throw new RuntimeException($code);
    }
}

function rpJson(string $path): array
{
    rpAssert(is_file($path) && ! is_link($path), 'private_file_required');

    return json_decode(file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
}

function rpSave(string $path, string $data): void
{
    $stream = fopen($path, 'x');
    rpAssert(is_resource($stream), 'exclusive_file_required');
    try {
        rpAssert(fwrite($stream, $data) === strlen($data), 'incomplete_backup');
        fflush($stream);
    } finally {
        fclose($stream);
    }
    chmod($path, 0600);
}

try {
    $input = json_decode(stream_get_contents(STDIN), true, 32, JSON_THROW_ON_ERROR);
    $action = $input['action'] ?? '';
    rpAssert(in_array($action, ['preflight', 'migrate', 'health', 'configure-fcm', 'configure-pusher', 'devices', 'push-test'], true), 'invalid_action');
    $release = $input['release']['private_release'] ?? '';
    rpAssert(is_string($release) && preg_match('~^'.preg_quote(RP_PRIVATE, '~').'/releases/[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}-[a-f0-9]{8}$~D', $release) === 1
        && realpath($release) === $release, 'release_scope_mismatch');
    rpAssert(rpJson(RP_PRIVATE.'/scope.json') === ['schema' => 1, 'domain' => RP_DOMAIN,
        'public_root' => '/home/u227071417/domains/dr-bike.shop/public_html/retail-platform'], 'scope_mismatch');
    rpAssert(rpJson($release.'/staging-release.json') === $input['release'], 'manifest_mismatch');
    $active = rpJson(RP_PRIVATE.'/shared/active-release.json');
    rpAssert($active['domain'] === RP_DOMAIN && $active['release'] === basename($release), 'active_release_mismatch');
    rpAssert(! is_file($release.'/bootstrap/cache/config.php'), 'cached_configuration_requires_review');
    require $release.'/vendor/autoload.php';
    $envPath = $release.'/.env';
    $envText = file_get_contents($envPath);
    $env = Dotenv\Dotenv::parse($envText);
    rpAssert(($env['APP_ENV'] ?? null) === 'staging' && ($env['PLATFORM_MODE'] ?? null) === 'platform'
        && ($env['APP_URL'] ?? null) === 'https://'.RP_DOMAIN
        && ($env['PLATFORM_DB_HOST'] ?? null) === 'localhost'
        && ($env['PLATFORM_DB_DATABASE'] ?? null) === RP_CENTRAL
        && ($env['PLATFORM_DB_USERNAME'] ?? null) === RP_CENTRAL
        && ($env['DB_DATABASE'] ?? null) === 'retail_unscoped_forbidden'
        && ($env['DB_USERNAME'] ?? null) === '' && ($env['DB_PASSWORD'] ?? null) === '', 'isolated_configuration_required');
    $claim = rpJson(RP_PRIVATE.'/shared/database-claim.json');
    rpAssert($claim['domain'] === RP_DOMAIN && $claim['databases']['central']['database'] === RP_CENTRAL, 'claim_mismatch');
    $pdo = new PDO('mysql:host=localhost;port=3306;dbname='.RP_CENTRAL.';charset=utf8mb4', RP_CENTRAL,
        $env['PLATFORM_DB_PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 15]);
    rpAssert($pdo->query('SELECT DATABASE()')->fetchColumn() === RP_CENTRAL, 'selected_database_mismatch');
    $anchor = $pdo->query('SELECT resource_uuid, store_uuid FROM _retail_platform_identity')->fetchAll(PDO::FETCH_ASSOC);
    rpAssert($anchor === [['resource_uuid' => $claim['databases']['central']['resource_uuid'],
        'store_uuid' => $claim['databases']['central']['store_uuid']]], 'database_identity_mismatch');
    $stores = $pdo->query('SELECT id FROM stores ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    rpAssert($stores === RP_STORES, 'unexpected_staging_stores');
    $migration = $pdo->prepare('SELECT COUNT(*) FROM migrations WHERE migration = ?');
    $migration->execute([RP_MIGRATION]);
    $migrated = (int) $migration->fetchColumn() === 1;
    $report = ['action' => $action, 'database' => RP_CENTRAL, 'identity_verified' => true, 'migration_applied' => $migrated];
    if ($action === 'preflight') {
        $report['runtime_enabled'] = ($env['PLATFORM_RUNTIME_ENABLED'] ?? 'false') === 'true';
        $report['external_delivery_enabled'] = ($env['PLATFORM_EXTERNAL_DELIVERY_ENABLED'] ?? 'false') === 'true';
    } else {
        rpAssert($action === 'migrate' || $migrated, 'runtime_migration_required');
        if ($action === 'migrate' && ! $migrated) {
            foreach (['platform_runtime_stores', 'platform_task_runs', 'platform_integration_connections', 'platform_integration_routes',
                'platform_webhook_receipts', 'platform_push_apps', 'platform_push_devices'] as $table) {
                $check = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = ?');
                $check->execute([RP_CENTRAL, $table]);
                rpAssert((int) $check->fetchColumn() === 0, 'partial_migration_requires_review');
            }
            // Consistent full central snapshot, private and validated before DDL.
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $pdo->beginTransaction();
            $snapshot = ['database' => RP_CENTRAL, 'identity' => $anchor, 'tables' => []];
            foreach ($pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as [$table, $kind]) {
                rpAssert($kind === 'BASE TABLE' && preg_match('/^[a-zA-Z0-9_]+$/D', $table) === 1, 'unsupported_snapshot_object');
                $snapshot['tables'][$table] = ['create' => $pdo->query('SHOW CREATE TABLE `'.$table.'`')->fetch(PDO::FETCH_NUM)[1],
                    'rows' => $pdo->query('SELECT * FROM `'.$table.'`')->fetchAll(PDO::FETCH_ASSOC)];
            }
            $pdo->commit();
            $raw = json_encode($snapshot, JSON_THROW_ON_ERROR);
            $backup = RP_PRIVATE.'/shared/phase9-central-before-'.gmdate('YmdHis').'-'.bin2hex(random_bytes(4)).'.json.gz';
            rpSave($backup, gzencode($raw, 9));
            rpAssert(gzdecode(file_get_contents($backup)) === $raw, 'snapshot_verification_failed');
            $report['backup'] = $backup;
            $report['backup_sha256'] = hash_file('sha256', $backup);
            $report['snapshot_tables'] = count($snapshot['tables']);
            rpSave($backup.'.sha256', $report['backup_sha256']);
        }
        $app = require $release.'/bootstrap/app.php';
        $kernel = $app->make(Kernel::class);
        $kernel->bootstrap();
        rpAssert(config('platform.mode') === 'platform' && config('database.connections.platform.database') === RP_CENTRAL,
            'runtime_configuration_mismatch');
        if ($action === 'migrate') {
            if (! $migrated) {
                rpAssert($kernel->call('migrate', ['--database' => 'platform', '--path' => 'database/platform-migrations/'.RP_MIGRATION.'.php', '--force' => true]) === 0,
                    'runtime_migration_failed');
            }
            $migration->execute([RP_MIGRATION]);
            rpAssert((int) $migration->fetchColumn() === 1, 'migration_readback_failed');
            $report['migration_applied'] = true;
        } elseif ($action === 'configure-fcm') {
            rpAssert(! config('platform_runtime.external_delivery_enabled'), 'external_delivery_must_remain_disabled');
            $service = $input['service_account'] ?? [];
            rpAssert(($service['project_id'] ?? '') === 'doctor-bike-platform', 'firebase_project_mismatch');
            $connections = app(IntegrationConnections::class);
            foreach (RP_STORES as $storeId) {
                $connections->save($storeId, 'fcm', ['project_id' => 'doctor-bike-platform', 'service_account' => $service], true);
            }
            foreach ([['admin', 'com.retailplatform.admin'], [RP_STORES[0], 'com.retailplatform.preview.storea'],
                [RP_STORES[1], 'com.retailplatform.preview.altamayoz']] as [$store, $package]) {
                rpAssert($kernel->call('platform:integration', ['action' => 'app', 'store' => $store,
                    '--application-id' => $package, '--project-id' => 'doctor-bike-platform', '--enable' => true, '--force' => true]) === 0, 'push_app_configuration_failed');
            }
            // Register devices, but keep outgoing delivery OFF except in a
            // reviewed one-shot command. No scheduler/cron change is made.
            $next = preg_replace('/^PLATFORM_RUNTIME_ENABLED=.*\R?/m', '', $envText);
            $next = preg_replace('/^PLATFORM_RUNTIME_ENVIRONMENT=.*\R?/m', '', $next);
            $next .= "\nPLATFORM_RUNTIME_ENABLED=true\nPLATFORM_RUNTIME_ENVIRONMENT=staging\n";
            $backup = RP_PRIVATE.'/shared/phase9-env-before-'.bin2hex(random_bytes(8));
            rpSave($backup, $envText);
            rpSave($backup.'-next', $next);
            rpAssert(file_get_contents($envPath) === $envText, 'env_changed_before_promotion');
            rpAssert(rename($backup.'-next', $envPath), 'env_promotion_failed');
            $report += ['fcm_connections' => 2, 'push_apps' => 3, 'runtime_enabled' => true, 'external_delivery_enabled' => false,
                'private_env_backup' => $backup];
        } elseif ($action === 'configure-pusher') {
            rpAssert(config('platform_runtime.enabled') && ! config('platform_runtime.external_delivery_enabled'), 'runtime_flags_mismatch');
            $target = $input['store_id'] ?? RP_STORES[0];
            rpAssert(in_array($target, RP_STORES, true), 'preview_pusher_store_required');
            $settings = $input['pusher_settings'] ?? [];
            app(IntegrationConnections::class)->validate('pusher', $settings);
            $db = DB::connection('platform');
            $before = $db->table('platform_integration_connections')->where('store_id', $target)
                ->where('environment', 'staging')->where('provider', 'pusher')->first();
            // Never replace an unrelated shop/provider or silently rotate keys.
            rpAssert($before === null || json_decode(Crypt::decryptString($before->encrypted_settings), true) === $settings, 'pusher_settings_changed');
            $backup = RP_PRIVATE.'/shared/phase9-pusher-before-'.bin2hex(random_bytes(8));
            rpSave($backup, json_encode(['store_id' => $target, 'row' => $before, 'env' => $envText], JSON_THROW_ON_ERROR));
            app(IntegrationConnections::class)->save($target, 'pusher', $settings, true);
            rpAssert(app(IntegrationConnections::class)->require($target, 'pusher') === $settings, 'pusher_readback_failed');
            $next = preg_replace('/^PLATFORM_REALTIME_DELIVERY_ENABLED=.*\R?/m', '', $envText);
            $next .= "\nPLATFORM_REALTIME_DELIVERY_ENABLED=true\n";
            rpSave($backup.'-next', $next);
            rpAssert(file_get_contents($envPath) === $envText, 'env_changed_before_promotion');
            rpAssert(rename($backup.'-next', $envPath), 'env_promotion_failed');
            $report += ['configured_store' => $target, 'realtime_delivery_enabled' => true,
                'external_delivery_enabled' => false, 'other_shop_modified' => false, 'private_backup' => $backup];
        } elseif ($action === 'health') {
            config()->set('platform_runtime.enabled', true);
            rpAssert(DB::connection('platform')->table('platform_jobs')
                ->where('queue', 'tenant-runtime')->count() === 0, 'runtime_queue_must_be_empty');
            $runs = app(TaskRuns::class);
            foreach (RP_STORES as $storeId) {
                $run = $runs->create($storeId, 'runtime.health', 'phase9-live-health-v1');
                $runs->enqueue($run);
                $report['health_run_ids'][] = $run->id;
            }
            rpAssert($kernel->call('queue:work', ['connection' => 'platform', '--queue' => 'tenant-runtime', '--stop-when-empty' => true,
                '--tries' => 1, '--timeout' => 60, '--max-time' => 60]) === 0, 'runtime_worker_failed');
            foreach ($report['health_run_ids'] as $id) {
                $row = DB::connection('platform')->table('platform_task_runs')->where('id', $id)->first();
                rpAssert($row->status === 'succeeded' && (int) $row->attempts === 1, 'health_run_not_succeeded');
            }
            rpAssert(! app(TenantContext::class)->active() && DB::getDefaultConnection() === 'mysql', 'tenant_context_not_reset');
            $report['both_shops_succeeded'] = true;
            $report['context_reset'] = true;
        } elseif ($action === 'devices') {
            $report['devices'] = DB::connection('platform')->table('platform_push_devices')
                ->where('environment', 'staging')->whereNull('revoked_at')
                ->get(['id', 'store_id', 'actor_kind', 'actor_id', 'app_id', 'last_seen_at'])->all();
        } elseif ($action === 'push-test') {
            $deviceId = $input['device_id'] ?? '';
            rpAssert(Str::isUuid($deviceId), 'exact_device_required');
            $db = DB::connection('platform');
            $device = $db->table('platform_push_devices')->where('id', $deviceId)->where('environment', 'staging')->whereNull('revoked_at')->first();
            rpAssert($device !== null && in_array($device->store_id, RP_STORES, true), 'preview_device_required');
            config()->set('platform_runtime.enabled', true);
            config()->set('platform_runtime.external_delivery_enabled', true);
            $title = $device->store_id === RP_STORES[0] ? 'فحص إشعارات دكتور بايك التجريبي' : 'فحص إشعارات التميّز التجريبي';
            $runId = app(PushRegistry::class)->queueToken($device->store_id,
                Crypt::decryptString($device->encrypted_token), $title, 'رسالة فحص معزولة لهذا الحساب والمحل فقط', ['type' => 'phase9_test']);
            // Only the exact new test run is executed, not arbitrary pending mail/jobs.
            app(TaskRuns::class)->execute($device->store_id, $runId);
            $run = $db->table('platform_task_runs')->where('id', $runId)->first();
            $report += ['task_run_id' => $runId, 'store_id' => $device->store_id, 'status' => $run->status, 'error_code' => $run->error_code];
            rpAssert($run->status === 'succeeded', 'test_push_not_succeeded');
        }
    }
    ob_end_clean();
    fwrite(STDOUT, json_encode($report, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).PHP_EOL);
} catch (Throwable $error) {
    ob_end_clean();
    $safe = preg_match('/^[a-z_]{1,100}$/D', $error->getMessage()) ? $error->getMessage() : 'runtime_operator_failed';
    fwrite(STDOUT, json_encode(($report ?? []) + ['error' => $safe, 'type' => get_class($error)]).PHP_EOL);
    exit(3);
}
