<?php
declare(strict_types=1);
const MS_ROOT = '/home/u227071417/retail-platform-staging';
const MS_STORE = '11111111-1111-4111-8111-111111111111';
function msAssert(bool $ok, string $code): void { if (!$ok) throw new RuntimeException($code); }
function msRead(string $path): string { msAssert(is_file($path) && !is_link($path), 'regular_meta_file_required'); return file_get_contents($path); }
function msWrite(string $path, string $bytes): void {
    $file = fopen($path, 'x'); msAssert(is_resource($file) && fwrite($file, $bytes) === strlen($bytes), 'meta_private_write_failed');
    fclose($file); chmod($path, 0600);
}
try {
    msAssert(PHP_SAPI === 'cli', 'cli_only'); umask(0077); ini_set('display_errors', '0'); ob_start();
    $input = $envelope['payload']; $manifest = $input['release']; $release = $manifest['private_release'] ?? '';
    msAssert(in_array($input['action'] ?? '', ['preview', 'apply'], true), 'explicit_meta_action_required');
    msAssert(preg_match('~^'.preg_quote(MS_ROOT, '~').'/releases/[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}-[a-f0-9]{8}$~D', $release) === 1 && realpath($release) === $release, 'meta_release_scope_changed');
    msAssert(json_decode(msRead($release.'/staging-release.json'), true, 64, JSON_THROW_ON_ERROR) === $manifest
        && json_decode(msRead(MS_ROOT.'/shared/active-release.json'), true, 64, JSON_THROW_ON_ERROR)['release'] === basename($release), 'meta_release_changed');
    foreach ($input['sources'] as $name => $hash) msAssert(hash_file('sha256', $release.'/'.$name) === $hash, 'reviewed_meta_source_changed');
    msAssert(!file_exists($release.'/bootstrap/cache/config.php'), 'meta_cached_config_requires_review');
    require $release.'/vendor/autoload.php'; $bytes = msRead($release.'/.env'); $env = Dotenv\Dotenv::parse($bytes);
    msAssert(($env['PLATFORM_DB_DATABASE'] ?? '') === 'u227071417_rp_central' && ($env['PLATFORM_DB_USERNAME'] ?? '') === 'u227071417_rp_central'
        && ($env['DB_DATABASE'] ?? '') === 'retail_unscoped_forbidden' && ($env['PLATFORM_MODE'] ?? '') === 'platform', 'isolated_meta_environment_required');
    $app = require $release.'/bootstrap/app.php'; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $db = Illuminate\Support\Facades\DB::connection('platform');
    msAssert($db->selectOne('SELECT DATABASE() AS name')->name === 'u227071417_rp_central', 'meta_central_identity_changed');
    $claim = json_decode(msRead(MS_ROOT.'/shared/database-claim.json'), true, 64, JSON_THROW_ON_ERROR);
    msAssert($db->table('_retail_platform_identity')->first()->resource_uuid === $claim['databases']['central']['resource_uuid'], 'meta_central_claim_changed');
    $store = App\Models\Platform\Store::findOrFail(MS_STORE);
    msAssert($store->database_name === 'u227071417_rp_drbike_new' && $store->slug === 'store-a', 'meta_store_binding_changed');
    $rows = $db->table('platform_integration_connections')->where(['environment' => config('platform_runtime.environment'), 'provider' => 'meta', 'enabled' => true])->get();
    msAssert($rows->count() === 1 && $rows[0]->store_id === MS_STORE, 'meta_send_scope_requires_review');
    $settings = app(App\Tenancy\Runtime\IntegrationConnections::class)->require(MS_STORE, 'meta');
    $count = preg_match_all('/^PLATFORM_META_WRITES_ENABLED=.*$/m', $bytes);
    msAssert($count <= 1, 'duplicate_meta_flag_denied');
    $next = $count ? preg_replace('/^PLATFORM_META_WRITES_ENABLED=.*$/m', 'PLATFORM_META_WRITES_ENABLED=true', $bytes)
        : rtrim($bytes, "\r\n")."\nPLATFORM_META_WRITES_ENABLED=true\n";
    $review = hash_hmac('sha256', json_encode([$manifest, hash('sha256', $bytes), $rows->toArray()], JSON_THROW_ON_ERROR), config('app.key'));
    $report = ['action' => $input['action'], 'store_id' => MS_STORE, 'flag' => 'PLATFORM_META_WRITES_ENABLED', 'already_enabled' => (bool) config('platform_runtime.meta_writes_enabled'),
        'review' => $review, 'provider_messages_sent' => 0, 'original_accessed' => false, 'database_business_writes' => false, 'applied' => false];
    if ($input['action'] === 'apply') {
        msAssert(is_string($input['review'] ?? null) && hash_equals($review, $input['review']), 'meta_activation_review_changed');
        foreach (['MESSENGER', 'INSTAGRAM'] as $platform) {
            if ($platform === 'INSTAGRAM' && empty($settings['instagram_business_account_id'])) continue;
            $response = Illuminate\Support\Facades\Http::withToken($settings['page_access_token'])->acceptJson()->connectTimeout(3)->timeout(8)->withoutRedirecting()
                ->get('https://graph.facebook.com/'.($settings['api_version'] ?? 'v25.0').'/'.$settings['page_id'].'/conversations', ['platform' => $platform, 'fields' => 'id', 'limit' => 1]);
            msAssert($response->successful() && strlen($response->body()) < 1048576 && is_array($response->json('data')), 'meta_account_read_preflight_failed');
        }
        $backup = MS_ROOT.'/shared/meta-env-before-'.bin2hex(random_bytes(12)); msWrite($backup, $bytes);
        $temporary = $release.'/.env.meta-'.bin2hex(random_bytes(8)); msWrite($temporary, $next);
        try {
            msAssert(hash_equals(hash('sha256', $bytes), hash_file('sha256', $release.'/.env')), 'meta_env_changed_before_promotion');
            msAssert(rename($temporary, $release.'/.env'), 'meta_env_promotion_failed');
        } finally { if (is_file($temporary) && !is_link($temporary)) unlink($temporary); }
        msAssert((Dotenv\Dotenv::parse(msRead($release.'/.env'))['PLATFORM_META_WRITES_ENABLED'] ?? '') === 'true', 'meta_flag_verification_failed');
        $report['applied'] = true; $report['backup'] = $backup;
    }
    ob_end_clean(); echo json_encode($report, JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    while (ob_get_level()) ob_end_clean();
    echo json_encode(['error' => preg_match('/^[a-z_]{1,90}$/D', $error->getMessage()) ? $error->getMessage() : 'meta_activation_failed', 'type' => get_class($error)]).PHP_EOL; exit(3);
}
