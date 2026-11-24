<?php

declare(strict_types=1);

// CLI-only synthetic media fixture. No migrations, original databases or rows.
ini_set('display_errors', '0');
ini_set('log_errors', '0');
umask(0077);

final class DeviceMediaScopeFailure extends RuntimeException {}

function mediaAssert(bool $valid, string $code): void
{
    if (! $valid) {
        throw new DeviceMediaScopeFailure($code);
    }
}

ob_start();
try {
    mediaAssert(PHP_SAPI === 'cli', 'cli_only');
    $private = '/home/u227071417/retail-platform-staging';
    $domain = 'retail-platform.dr-bike.shop';
    $input = json_decode(stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
    $release = $input['release']['private_release'] ?? '';
    mediaAssert(is_string($release) && preg_match('~^'.preg_quote($private, '~').'/releases/[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}-[a-f0-9]{8}$~D', $release) === 1
        && realpath($release) === $release, 'release_scope');
    mediaAssert(json_decode(file_get_contents($release.'/staging-release.json'), true, 16, JSON_THROW_ON_ERROR) === $input['release'], 'release_changed');
    $scope = json_decode(file_get_contents($private.'/scope.json'), true, 8, JSON_THROW_ON_ERROR);
    mediaAssert($scope === ['schema' => 1, 'domain' => $domain, 'public_root' => '/home/u227071417/domains/dr-bike.shop/public_html/retail-platform'], 'scope_changed');
    $active = json_decode(file_get_contents($private.'/shared/active-release.json'), true, 8, JSON_THROW_ON_ERROR);
    mediaAssert($active['domain'] === $domain && $active['release'] === basename($release), 'activation_changed');
    $operator = $input['operator'] ?? '';
    mediaAssert(is_string($operator) && preg_match('~^'.preg_quote($private, '~').'/shared/device-media-[a-f0-9]{32}$~D', $operator) === 1
        && realpath($operator) === $operator, 'operator_scope');
    $video = $operator.'/qa-motion.mp4';
    mediaAssert(! is_link($video) && is_file($video) && filesize($video) > 1024 && filesize($video) < 5242880
        && preg_match('/^[a-f0-9]{64}$/D', $input['sha256'] ?? '') === 1
        && hash_equals($input['sha256'], hash_file('sha256', $video)) && mime_content_type($video) === 'video/mp4', 'fixture_invalid');
    $claim = json_decode(file_get_contents($private.'/shared/database-claim.json'), true, 16, JSON_THROW_ON_ERROR);
    mediaAssert($claim['domain'] === $domain && $claim['databases']['central']['database'] === 'u227071417_rp_central', 'claim_scope');
    chdir($release);
    require $release.'/vendor/autoload.php';
    $app = require $release.'/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    mediaAssert(config('platform.mode') === 'platform'
        && Illuminate\Support\Facades\DB::connection('platform')->getDatabaseName() === 'u227071417_rp_central', 'platform_scope');
    mediaAssert(config('tenant_operations.files_root') === $release.'/storage/app/tenant-files', 'files_scope');
    Illuminate\Support\Facades\Http::preventStrayRequests();
    $centralMarker = Illuminate\Support\Facades\DB::connection('platform')->table('_retail_platform_identity')->first();
    mediaAssert($centralMarker->resource_uuid === $claim['databases']['central']['resource_uuid']
        && $centralMarker->store_uuid === $claim['databases']['central']['store_uuid'], 'central_identity');
    $stores = [
        'doctor_bike_preview' => ['11111111-1111-4111-8111-111111111111', 'store-a', 'u227071417_rp_bike'],
        'altamayoz_preview' => ['33333333-3333-4333-8333-333333333333', 'altamayoz', 'u227071417_rp_tamayoz'],
    ];
    $results = [];
    foreach ($stores as $role => [$id, $slug, $database]) {
        $store = App\Models\Platform\Store::findOrFail($id);
        mediaAssert($store->slug === $slug && $store->status === 'active' && $store->database_name === $database
            && $claim['databases'][$role]['database'] === $database && $claim['databases'][$role]['store_uuid'] === $id, 'store_scope');
        $lock = app(App\Tenancy\Operations\StoreOperationLock::class)->acquire($id, 5);
        try {
            $results[] = app(App\Tenancy\Operations\TenantExecution::class)->run($store, function ($connection) use ($id, $slug, $database, $claim, $role, $video, $input, $operator) {
                mediaAssert($connection->getDatabaseName() === $database, 'tenant_scope');
                $marker = $connection->table('_retail_platform_identity')->first();
                mediaAssert($marker->store_uuid === $id && $marker->resource_uuid === $claim['databases'][$role]['resource_uuid'], 'tenant_identity');
                mediaAssert((string) $connection->table('app_settings')->where('key', 'staging_preview_seed_version')->value('value') === '1'
                    && $connection->table('products')->where('id', 1)->where('model', 'DEMO')->where('product_code', '900001')->exists()
                    && $connection->table('online_store_listings')->where('id', 1)->where('product_id', 1)->exists(), 'synthetic_product_required');
                $relative = 'tenants/'.$id.'/public/qa-device-motion-v1.mp4';
                $target = app(App\Tenancy\Operations\TenantFiles::class)->path('public/qa-device-motion-v1.mp4');
                $poster = 'tenants/'.$id.'/public/preview-product-1.png';
                mediaAssert(is_file(app(App\Tenancy\Operations\TenantFiles::class)->path('public/preview-product-1.png')), 'poster_missing');
                $before = $connection->table('online_store_media_presentations')->where('online_store_listing_id', 1)->get()->toJson();
                mediaAssert(file_put_contents($operator.'/'.$slug.'-media-before.json', $before, LOCK_EX) !== false, 'snapshot_failed');
                if (is_file($target)) {
                    mediaAssert(hash_equals($input['sha256'], hash_file('sha256', $target)), 'existing_media_changed');
                } else {
                    $stream = fopen($target, 'x');
                    mediaAssert(is_resource($stream), 'media_create_failed');
                    try {
                        $source = fopen($video, 'r');
                        mediaAssert(stream_copy_to_stream($source, $stream) === filesize($video), 'media_copy_failed');
                        fclose($source);
                    } finally {
                        fclose($stream);
                    }
                    chmod($target, 0600);
                }
                $metadata = json_encode(['media_type' => 'video', 'mime_type' => 'video/mp4', 'poster_path' => $poster,
                    'synthetic' => true, 'qa_fixture' => 'device-motion-v1'], JSON_THROW_ON_ERROR);
                $rows = $connection->table('online_store_media_presentations')->where('store_media_path', $relative)->get();
                mediaAssert($rows->count() <= 1, 'duplicate_fixture');
                if ($rows->isEmpty()) {
                    $connection->table('online_store_media_presentations')->insert(['online_store_listing_id' => 1,
                        'source_type' => 'store_specific', 'store_media_path' => $relative, 'media_metadata' => $metadata,
                        'is_main' => false, 'is_visible' => true, 'sort_order' => 10, 'created_at' => now(), 'updated_at' => now()]);
                } else {
                    $actualMetadata = json_decode($rows[0]->media_metadata, true, 8, JSON_THROW_ON_ERROR);
                    $expectedMetadata = json_decode($metadata, true, 8, JSON_THROW_ON_ERROR);
                    ksort($actualMetadata);
                    ksort($expectedMetadata);
                    mediaAssert((int) $rows[0]->online_store_listing_id === 1
                        && $actualMetadata === $expectedMetadata, 'existing_fixture_changed');
                }

                return ['store' => $slug, 'video_sha256' => $input['sha256'], 'synthetic_only' => true, 'media_ready' => true];
            });
        } finally {
            $lock();
        }
    }
    ob_end_clean();
    echo json_encode(['complete' => true, 'results' => $results], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    ob_end_clean();
    echo json_encode(['complete' => false, 'error' => $error instanceof DeviceMediaScopeFailure ? $error->getMessage() : 'device_media_failed',
        'type' => get_class($error)], JSON_THROW_ON_ERROR).PHP_EOL;
    exit(2);
}
