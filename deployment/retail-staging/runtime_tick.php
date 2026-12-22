<?php

declare(strict_types=1);

use App\Models\Platform\Store;
use App\Services\SpecialTasks\SpecialTaskRolloverService;
use App\Tenancy\Operations\StoreOperationLock;
use App\Tenancy\Runtime\RuntimeScope;
use App\Tenancy\Runtime\ScheduledStoreTasks;
use App\Tenancy\StoreResolver;
use App\Tenancy\Runtime\BusinessPushOutbox;
use App\Tenancy\Runtime\TaskRuns;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

// Claim-guarded hosting runner. Reviewed per-store schedules and push delivery
// execute through the tenant runtime; no legacy or global queue worker starts here.
ini_set('display_errors', '0');
ini_set('log_errors', '0');
umask(0077);
ob_start();
const RT_ROOT = '/home/u227071417/retail-platform-staging';
const RT_DOMAIN = 'retail-platform.dr-bike.shop';
const RT_DBS = ['central' => 'u227071417_rp_central', 'doctor_bike_preview' => 'u227071417_rp_bike', 'altamayoz_preview' => 'u227071417_rp_tamayoz'];
const RT_STORES = ['doctor_bike_preview' => '11111111-1111-4111-8111-111111111111', 'altamayoz_preview' => '33333333-3333-4333-8333-333333333333'];

function rtAssert(bool $ok, string $code): void { if (! $ok) throw new RuntimeException($code); }
function rtJson(string $path): array {
    rtAssert(is_file($path) && ! is_link($path), 'private_regular_file_required');
    return json_decode(file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
}
function rtIdentity(PDO $pdo, array $claim, string $role): void {
    rtAssert($pdo->query('SELECT DATABASE()')->fetchColumn() === RT_DBS[$role], 'database_scope_changed');
    $rows = $pdo->query('SELECT resource_uuid,store_uuid FROM _retail_platform_identity')->fetchAll(PDO::FETCH_ASSOC);
    rtAssert(count($rows) === 1 && $rows[0]['resource_uuid'] === $claim['databases'][$role]['resource_uuid']
        && $rows[0]['store_uuid'] === $claim['databases'][$role]['store_uuid'], 'database_identity_mismatch');
}

function rtRolloverSpecialTasks(array $previous, float $deadline): array {
    $results = $previous;
    foreach (Store::query()->where('status', 'active')->orderBy('id')->cursor() as $store) {
        if (microtime(true) >= $deadline) break;
        $now = Carbon::now($store->timezone);
        $week = $now->copy()->startOfWeek(Carbon::SATURDAY)->toDateString();
        if (($results[$store->id]['week'] ?? null) === $week && ($results[$store->id]['status'] ?? null) === 'succeeded') continue;
        try {
            app(StoreResolver::class)->requireStore($store);
            $moved = app(StoreOperationLock::class)->run($store->id, fn () => app(RuntimeScope::class)->run($store,
                fn () => app(SpecialTaskRolloverService::class)->moveEndingWeekToNoDate($now)));
            $results[$store->id] = ['week' => $week, 'status' => 'succeeded', 'moved' => $moved, 'finished_at' => gmdate(DATE_ATOM)];
        } catch (Throwable $error) {
            $results[$store->id] = ['week' => $week, 'status' => 'deferred', 'finished_at' => gmdate(DATE_ATOM)];
        }
    }

    return $results;
}

try {
    rtAssert(PHP_SAPI === 'cli' && count($argv) === 2 && in_array($argv[1], ['--dry-run', '--run'], true), 'explicit_cli_mode_required');
    $execute = $argv[1] === '--run';
    rtAssert(realpath(RT_ROOT.'/shared') === RT_ROOT.'/shared', 'private_root_changed');
    rtAssert(rtJson(RT_ROOT.'/scope.json') === ['schema' => 1, 'domain' => RT_DOMAIN,
        'public_root' => '/home/u227071417/domains/dr-bike.shop/public_html/retail-platform'], 'scope_mismatch');
    $active = rtJson(RT_ROOT.'/shared/active-release.json');
    rtAssert($active['domain'] === RT_DOMAIN && preg_match('/^[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}-[a-f0-9]{8}$/D', $active['release']) === 1, 'active_release_scope');
    $release = RT_ROOT.'/releases/'.$active['release'];
    rtAssert(realpath($release) === $release && ! is_file($release.'/bootstrap/cache/config.php'), 'release_configuration_requires_review');
    $manifest = rtJson($release.'/staging-release.json');
    rtAssert($manifest['private_release'] === $release && $manifest['domain'] === RT_DOMAIN
        && $manifest['source_revision'] === $active['revision'], 'release_manifest_changed');
    require $release.'/vendor/autoload.php';
    $env = Dotenv\Dotenv::parse(file_get_contents($release.'/.env'));
    rtAssert(($env['APP_ENV'] ?? '') === 'staging' && ($env['PLATFORM_MODE'] ?? '') === 'platform'
        && ($env['APP_URL'] ?? '') === 'https://'.RT_DOMAIN && ($env['PLATFORM_DB_HOST'] ?? '') === 'localhost'
        && ($env['PLATFORM_DB_DATABASE'] ?? '') === RT_DBS['central'] && ($env['PLATFORM_DB_USERNAME'] ?? '') === RT_DBS['central']
        && ($env['DB_DATABASE'] ?? '') === 'retail_unscoped_forbidden' && ($env['DB_USERNAME'] ?? '') === '' && ($env['DB_PASSWORD'] ?? '') === '', 'isolated_configuration_required');
    $claim = rtJson(RT_ROOT.'/shared/database-claim.json');
    rtAssert($claim['domain'] === RT_DOMAIN, 'claim_domain');
    $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10];
    $central = new PDO('mysql:host=localhost;dbname='.RT_DBS['central'].';charset=utf8mb4', RT_DBS['central'], $env['PLATFORM_DB_PASSWORD'], $options);
    rtIdentity($central, $claim, 'central');
    $cipher = new Illuminate\Encryption\Encrypter(base64_decode(substr($env['APP_KEY'], 7)), 'AES-256-CBC');
    $boundStores = $central->prepare('SELECT id,database_name,connection_config FROM stores WHERE id IN (?, ?) ORDER BY id');
    $boundStores->execute(array_values(RT_STORES));
    $rows = $boundStores->fetchAll(PDO::FETCH_ASSOC);
    rtAssert(array_column($rows, 'id') === array_values(RT_STORES), 'store_scope_changed');
    foreach (RT_STORES as $role => $id) {
        $row = array_values(array_filter($rows, fn ($row) => $row['id'] === $id))[0];
        $profile = json_decode($cipher->decryptString($row['connection_config']), true, 32, JSON_THROW_ON_ERROR);
        rtAssert($row['database_name'] === RT_DBS[$role] && $profile['database'] === RT_DBS[$role]
            && $profile['username'] === RT_DBS[$role] && $profile['host'] === 'localhost' && (int) $profile['port'] === 3306, 'tenant_profile_changed');
        $tenant = new PDO('mysql:host=localhost;dbname='.RT_DBS[$role].';charset=utf8mb4', $profile['username'], $profile['password'], $options);
        rtIdentity($tenant, $claim, $role);
        foreach (['employee_push_outbox', 'employee_identity_outbox'] as $table) {
            $tenant->query('SELECT COUNT(*) FROM `'.$table.'`')->fetchColumn();
        }
    }
    $app = require $release.'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    rtAssert(config('platform.mode') === 'platform' && config('platform_runtime.enabled')
        && config('platform_runtime.environment') === 'staging' && ! config('platform_runtime.external_delivery_enabled'), 'runtime_flags_require_review');
    $report = ['schema' => 1, 'service' => 'retail-runtime-push', 'environment' => 'staging', 'domain' => RT_DOMAIN,
        'mode' => $execute ? 'run' : 'dry-run', 'identity_verified' => true, 'created_push_runs' => 0, 'processed_meta_stores' => 0, 'processed_zip_stores' => 0, 'states' => [], 'finished_at' => gmdate(DATE_ATOM)];
    if ($execute) {
        $lockPath = RT_ROOT.'/shared/retail-runtime-push.lock';
        rtAssert(! is_link($lockPath), 'runner_lock_linked');
        $lock = fopen($lockPath, 'c');
        rtAssert($lock !== false && flock($lock, LOCK_EX | LOCK_NB), 'runner_already_active');
        chmod($lockPath, 0600);
        $deadline = microtime(true) + 45;
        $health = RT_ROOT.'/shared/retail-runtime-push-health.json';
        $previousHealth = file_exists($health) || is_link($health) ? rtJson($health) : [];
        rtAssert(($previousHealth['service'] ?? $report['service']) === $report['service'], 'health_file_scope_changed');
        // Run once per store's local Saturday week. A missed Saturday or failed
        // execution is retried automatically on subsequent cron ticks.
        $report['special_task_rollovers'] = rtRolloverSpecialTasks($previousHealth['special_task_rollovers'] ?? [], $deadline);
        $scheduler = app(ScheduledStoreTasks::class);
        $report['scheduled_stores'] = $scheduler->dispatch(CarbonImmutable::now('UTC')->startOfMinute());
        $report['scheduled_runs'] = $scheduler->executePending($deadline);
        $report['processed_zip_stores'] = $report['scheduled_runs']['tasks']['stock-images:queue-work']['succeeded'] ?? 0;
        // Only explicitly bound poll-mode pages. No webhook subscription changes,
        // provider message sends, mail or original scheduler are made here.
        foreach (RT_STORES as $id) {
            if (microtime(true) >= $deadline) break;
            $bound = DB::connection('platform')->table('platform_integration_connections')->where([
                'store_id' => $id, 'environment' => 'staging', 'provider' => 'meta', 'enabled' => true,
            ])->exists();
            if (!$bound) continue;
            try {
                $settings = app(\App\Tenancy\Runtime\IntegrationConnections::class)->require($id, 'meta');
                if (($settings['receive_mode'] ?? null) !== 'poll') continue;
                // The runner flock serializes polls. Meta acquires the shop lock
                // only for its short, guarded local commit after HTTP completes.
                app(\App\Tenancy\Runtime\MetaConversationPoll::class)->execute(Store::findOrFail($id));
                $report['states']['meta_succeeded'] = ($report['states']['meta_succeeded'] ?? 0) + 1;
                $report['processed_meta_stores']++;
            } catch (\Throwable) { $report['states']['meta_deferred'] = ($report['states']['meta_deferred'] ?? 0) + 1; }
        }
        // Deliver the tenant outbox after the scheduled notification commands commit.
        config()->set('platform_runtime.external_delivery_enabled', true);
        $pushStores = DB::connection('platform')->table('platform_integration_connections')->where([
            'environment' => config('platform_runtime.environment'), 'provider' => 'fcm', 'enabled' => true,
        ])->pluck('store_id')->all();
        foreach ($pushStores as $id) {
            if (microtime(true) >= $deadline) break;
            try {
                $store = app(StoreResolver::class)->requireStore(Store::findOrFail($id));
                $report['created_push_runs'] += app(BusinessPushOutbox::class)->dispatch($store, enqueue: false);
            } catch (Throwable) {
                $report['states']['push_deferred'] = ($report['states']['push_deferred'] ?? 0) + 1;
            }
        }
        $pending = DB::connection('platform')->table('platform_task_runs')->whereIn('store_id', $pushStores)
            ->where(['environment' => 'staging', 'task' => 'runtime.push', 'status' => 'queued'])->orderBy('created_at')->orderBy('id')->limit(50)->get();
        foreach ($pending as $run) {
            if (microtime(true) >= $deadline) break;
            try {
                app(TaskRuns::class)->execute($run->store_id, $run->id);
            } catch (Throwable) {
                // Keep other shops and their scheduled jobs moving after a failure.
            }
            $state = DB::connection('platform')->table('platform_task_runs')->where('id', $run->id)->value('status');
            $report['states'][$state] = ($report['states'][$state] ?? 0) + 1;
        }
        config()->set('platform_runtime.external_delivery_enabled', false);
        $report['backup_runs'] = $scheduler->executePending($deadline, backups: true);
        $report['finished_at'] = gmdate(DATE_ATOM);
        if (file_exists($health) || is_link($health)) {
            rtAssert((rtJson($health)['service'] ?? '') === $report['service'], 'health_file_scope_changed');
        }
        $temporary = $health.'.'.bin2hex(random_bytes(8));
        $stream = fopen($temporary, 'x');
        rtAssert($stream !== false, 'health_file_unavailable');
        $json = json_encode($report, JSON_THROW_ON_ERROR);
        rtAssert(fwrite($stream, $json) === strlen($json), 'health_write_failed');
        fclose($stream);
        rtAssert(rename($temporary, $health), 'health_promotion_failed');
        flock($lock, LOCK_UN);
        fclose($lock);
    }
    ob_end_clean();
    echo json_encode($report, JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    while (ob_get_level()) ob_end_clean();
    $code = preg_match('/^[a-z_]{1,80}$/D', $error->getMessage()) ? $error->getMessage() : 'runtime_tick_unavailable';
    echo json_encode(['service' => 'retail-runtime-push', 'error' => $code]).PHP_EOL;
    exit(3);
}
