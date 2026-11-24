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
require __DIR__.'/device_checkout_edges.php';

use function RetailStaging\uiAssert;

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
    uiAssert(is_string($operator) && preg_match('~^'.preg_quote($private, '~').'/shared/device-checkout-[a-f0-9]{32}$~D', $operator) === 1
        && realpath($operator) === $operator, 'operator_scope');
    uiAssert(in_array($input['mode'] ?? null, ['begin', 'price', 'stock', 'hidden', 'maintenance', 'restore'], true), 'invalid_mode');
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

    $id = '11111111-1111-4111-8111-111111111111';
    $database = 'u227071417_rp_bike';
    $store = Store::findOrFail($id);
    uiAssert($store->slug === 'store-a' && $store->status === 'active' && $store->database_name === $database
        && $claim['databases']['doctor_bike_preview']['database'] === $database
        && $claim['databases']['doctor_bike_preview']['store_uuid'] === $id, 'store_scope');
    $unlock = app(StoreOperationLock::class)->acquire($id, 5);
    try {
        $result = app(TenantExecution::class)->run($store, function ($db) use ($id, $database, $claim, $input, $private, $operator) {
            uiAssert($db->getDatabaseName() === $database, 'tenant_scope');
            $marker = $db->table('_retail_platform_identity')->first();
            uiAssert($marker->store_uuid === $id && $marker->resource_uuid === $claim['databases']['doctor_bike_preview']['resource_uuid'], 'tenant_identity');
            uiAssert((string) $db->table('app_settings')->where('key', 'staging_preview_seed_version')->value('value') === '1'
                && $db->table('products')->where('id', 1)->where('model', 'DEMO')->where('product_code', '900001')->exists(), 'synthetic_product_required');
            if ($input['mode'] === 'begin') {
                $before = RetailStaging\checkoutEdgeState($db);
                uiAssert((float) $before['price'] === 100.0 && $before['stock'] === 250 && $before['status'] === 'published' && $before['maintenance'] === 0, 'unexpected_edge_baseline');
                $snapshot = ['store_uuid' => $id, 'database' => $database, 'before' => $before,
                    'orders' => $db->table('sales_orders')->count(), 'lines' => $db->table('sales_order_items')->count()];
                $bytes = json_encode($snapshot, JSON_THROW_ON_ERROR);
                $path = $operator.'/store-a-edge-before.json';
                $stream = fopen($path, 'x');
                uiAssert(is_resource($stream), 'snapshot_failed');
                try {
                    uiAssert(fwrite($stream, $bytes) === strlen($bytes) && fflush($stream), 'snapshot_failed');
                } finally {
                    fclose($stream);
                }
                $digest = hash('sha256', $bytes);
                uiAssert(hash_equals($digest, hash_file('sha256', $path)), 'snapshot_failed');

                return ['snapshot' => $path, 'snapshot_sha256' => $digest, 'state' => $before,
                    'orders' => $snapshot['orders'], 'lines' => $snapshot['lines']];
            }
            $path = $input['snapshot'] ?? '';
            uiAssert(is_string($path) && preg_match('~^'.preg_quote($private, '~').'/shared/device-checkout-[a-f0-9]{32}/store-a-edge-before.json$~D', $path) === 1
                && realpath($path) === $path && ! is_link($path), 'snapshot_scope');
            uiAssert(preg_match('/^[a-f0-9]{64}$/D', $input['snapshot_sha256'] ?? '') === 1
                && hash_equals($input['snapshot_sha256'], hash_file('sha256', $path)), 'snapshot_changed');
            $snapshot = json_decode(file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
            uiAssert($snapshot['store_uuid'] === $id && $snapshot['database'] === $database
                && $db->table('sales_orders')->count() === $snapshot['orders']
                && $db->table('sales_order_items')->count() === $snapshot['lines'], 'unexpected_order_effects');

            return ['state' => RetailStaging\checkoutEdgeApply($db, $snapshot['before'], $input['mode']),
                'orders_unchanged' => true, 'lines_unchanged' => true];
        });
    } finally {
        $unlock();
    }
    ob_end_clean();
    echo json_encode(['complete' => true, 'mode' => $input['mode'], 'result' => $result], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    ob_end_clean();
    echo json_encode(['complete' => false, 'error' => $error instanceof UiFixtureFailure ? $error->getMessage() : 'checkout_edge_failed',
        'type' => get_class($error)], JSON_THROW_ON_ERROR).PHP_EOL;
    exit(2);
}
