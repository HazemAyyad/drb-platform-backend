<?php

declare(strict_types=1);
use App\Models\Platform\Store;
use App\Tenancy\Operations\StoreOperationLock;
use App\Tenancy\Operations\TenantExecution;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RetailStaging\UiFixtureFailure;

// CLI operator for the two claimed synthetic staging tenants only.
ini_set('display_errors', '0');
ini_set('log_errors', '0');
umask(0077);
require __DIR__.'/device_engagement_fixtures.php';

use function RetailStaging\uiAssert;
use function RetailStaging\uiFixturePlan;
use function RetailStaging\uiFixtureRows;

ob_start();
try {
    uiAssert(PHP_SAPI === 'cli', 'cli_only');
    $private = '/home/u227071417/retail-platform-staging';
    $domain = 'retail-platform.dr-bike.shop';
    $input = json_decode(stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
    $release = $input['release']['private_release'] ?? '';
    uiAssert(is_string($release) && preg_match('~^'.preg_quote($private, '~').'/releases/[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}-[a-f0-9]{8}$~D', $release) === 1
        && realpath($release) === $release, 'release_scope');
    uiAssert(json_decode(file_get_contents($release.'/staging-release.json'), true, 16, JSON_THROW_ON_ERROR) === $input['release'], 'release_changed');
    $scope = json_decode(file_get_contents($private.'/scope.json'), true, 8, JSON_THROW_ON_ERROR);
    uiAssert($scope === ['schema' => 1, 'domain' => $domain, 'public_root' => '/home/u227071417/domains/dr-bike.shop/public_html/retail-platform'], 'scope_changed');
    $active = json_decode(file_get_contents($private.'/shared/active-release.json'), true, 8, JSON_THROW_ON_ERROR);
    uiAssert($active['domain'] === $domain && $active['release'] === basename($release), 'activation_changed');
    $operator = $input['operator'] ?? '';
    uiAssert(is_string($operator) && preg_match('~^'.preg_quote($private, '~').'/shared/device-engagement-[a-f0-9]{32}$~D', $operator) === 1
        && realpath($operator) === $operator, 'operator_scope');
    uiAssert(in_array($input['mode'] ?? null, ['preview', 'apply'], true), 'invalid_mode');
    $apply = $input['mode'] === 'apply';
    $claim = json_decode(file_get_contents($private.'/shared/database-claim.json'), true, 16, JSON_THROW_ON_ERROR);
    uiAssert($claim['domain'] === $domain && $claim['databases']['central']['database'] === 'u227071417_rp_central', 'claim_scope');
    chdir($release);
    require $release.'/vendor/autoload.php';
    $app = require $release.'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    uiAssert(config('platform.mode') === 'platform'
        && DB::connection('platform')->getDatabaseName() === 'u227071417_rp_central', 'platform_scope');
    Http::preventStrayRequests();
    $central = DB::connection('platform')->table('_retail_platform_identity')->first();
    uiAssert($central->resource_uuid === $claim['databases']['central']['resource_uuid']
        && $central->store_uuid === $claim['databases']['central']['store_uuid'], 'central_identity');
    $stores = [
        'doctor_bike_preview' => ['11111111-1111-4111-8111-111111111111', 'store-a', 'u227071417_rp_bike'],
        'altamayoz_preview' => ['33333333-3333-4333-8333-333333333333', 'altamayoz', 'u227071417_rp_tamayoz'],
    ];
    $results = [];
    foreach ($stores as $role => [$id, $slug, $database]) {
        $store = Store::findOrFail($id);
        uiAssert($store->slug === $slug && $store->status === 'active' && $store->database_name === $database
            && $claim['databases'][$role]['database'] === $database && $claim['databases'][$role]['store_uuid'] === $id, 'store_scope');
        $unlock = app(StoreOperationLock::class)->acquire($id, 5);
        try {
            $results[] = app(TenantExecution::class)->run($store, function ($connection) use ($id, $slug, $database, $role, $claim, $apply, $operator) {
                uiAssert($connection->getDatabaseName() === $database, 'tenant_scope');
                $marker = $connection->table('_retail_platform_identity')->first();
                uiAssert($marker->store_uuid === $id && $marker->resource_uuid === $claim['databases'][$role]['resource_uuid'], 'tenant_identity');
                uiAssert((string) $connection->table('app_settings')->where('key', 'staging_preview_seed_version')->value('value') === '1'
                    && $connection->table('products')->where('id', 1)->where('model', 'DEMO')->where('product_code', '900001')->exists()
                    && $connection->table('online_store_listings')->where('id', 1)->where('product_id', 1)->where('status', 'published')->exists()
                    && ! $connection->table('online_store_listings')->where('id', 9999999999999)->exists(), 'synthetic_catalog_required');
                $recipients = [];
                foreach (['retail', 'dual', 'wholesale'] as $accountRole) {
                    $users = $connection->table('users')->where('email', $accountRole.'@'.$slug.'.preview.example.invalid')->where('type', 'User')->where('is_blocked', false)->get();
                    uiAssert($users->count() === 1, 'synthetic_customer_required');
                    $recipients[] = (int) $users->first()->id;
                }
                $plan = uiFixturePlan($id, $slug, $recipients);
                $preview = uiFixtureRows($connection, $plan, false);
                if ($apply) {
                    $path = $operator.'/'.$slug.'-before.json';
                    $snapshot = [
                        'campaigns' => $connection->table('online_store_popup_campaigns')->where('name', $plan['campaign']['name'])->get(),
                        'notifications' => $connection->table('admin_notifications')->whereIn('recipient_user_id', $recipients)->whereIn('title', array_column($plan['notifications'], 'title'))->get(),
                    ];
                    $stream = fopen($path, 'x');
                    uiAssert(is_resource($stream), 'snapshot_failed');
                    try {
                        $bytes = json_encode($snapshot, JSON_THROW_ON_ERROR);
                        uiAssert(fwrite($stream, $bytes) === strlen($bytes) && fflush($stream), 'snapshot_failed');
                    } finally {
                        fclose($stream);
                    }
                    uiAssert(hash_equals(hash('sha256', $bytes), hash_file('sha256', $path)), 'snapshot_failed');
                }

                return ['store' => $slug, 'preview' => $preview,
                    'result' => $apply ? uiFixtureRows($connection, $plan, true) : $preview, 'synthetic_only' => true];
            });
        } finally {
            $unlock();
        }
    }
    ob_end_clean();
    echo json_encode(['complete' => true, 'mode' => $input['mode'], 'results' => $results], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    ob_end_clean();
    echo json_encode(['complete' => false, 'error' => $error instanceof UiFixtureFailure ? $error->getMessage() : 'ui_fixture_failed',
        'type' => get_class($error)], JSON_THROW_ON_ERROR).PHP_EOL;
    exit(2);
}
