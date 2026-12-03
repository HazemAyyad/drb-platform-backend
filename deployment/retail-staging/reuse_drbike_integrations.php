<?php
declare(strict_types=1);
// Reads only the original env. Never opens the original database or changes a webhook.
const RI_ROOT = '/home/u227071417/retail-platform-staging';
const RI_STORE = '11111111-1111-4111-8111-111111111111';
const RI_DATABASE = 'u227071417_rp_drbike_new';
const RI_ORIGINAL_ENV = '/home/u227071417/domains/dr-bike.shop/public_html/dr-bike/.env';
function riAssert(bool $ok, string $code): void { if (!$ok) throw new RuntimeException($code); }
function riJson(string $path): array {
    riAssert(is_file($path) && !is_link($path), 'regular_private_file_required');
    return json_decode(file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
}
try {
    riAssert(PHP_SAPI === 'cli', 'cli_only'); umask(0077); ini_set('display_errors', '0'); ob_start();
    $input = $envelope['payload']; $manifest = $input['release']; $release = $manifest['private_release'] ?? '';
    riAssert(in_array($input['action'] ?? '', ['preview', 'apply', 'diagnose'], true), 'explicit_binding_action_required');
    riAssert(preg_match('~^'.preg_quote(RI_ROOT, '~').'/releases/[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}-[a-f0-9]{8}$~D', $release) === 1 && realpath($release) === $release, 'release_scope_changed');
    riAssert(riJson($release.'/staging-release.json') === $manifest && riJson(RI_ROOT.'/shared/active-release.json')['release'] === basename($release), 'release_metadata_changed');
    foreach ($input['sources'] as $name => $hash) riAssert(hash_file('sha256', $release.'/'.$name) === $hash, 'reviewed_binding_source_changed');
    require $release.'/vendor/autoload.php';
    $env = Dotenv\Dotenv::parse(file_get_contents($release.'/.env'));
    riAssert(($env['PLATFORM_DB_DATABASE'] ?? '') === 'u227071417_rp_central' && ($env['PLATFORM_DB_USERNAME'] ?? '') === 'u227071417_rp_central' && ($env['DB_DATABASE'] ?? '') === 'retail_unscoped_forbidden', 'isolated_environment_required');
    $app = require $release.'/bootstrap/app.php'; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $central = Illuminate\Support\Facades\DB::connection('platform');
    riAssert($central->selectOne('SELECT DATABASE() AS name')->name === 'u227071417_rp_central', 'central_identity_changed');
    $claim = riJson(RI_ROOT.'/shared/database-claim.json');
    riAssert($central->table('_retail_platform_identity')->first()->resource_uuid === $claim['databases']['central']['resource_uuid'], 'central_claim_changed');
    $store = App\Models\Platform\Store::findOrFail(RI_STORE); $profile = $store->connection_config;
    riAssert($store->slug === 'store-a' && $store->database_name === RI_DATABASE && $profile['database'] === RI_DATABASE && $profile['username'] === RI_DATABASE && $profile['host'] === 'localhost', 'doctor_bike_profile_changed');
    riAssert(is_file(RI_ORIGINAL_ENV) && !is_link(RI_ORIGINAL_ENV), 'original_env_unavailable');
    $original = Dotenv\Dotenv::parse(file_get_contents(RI_ORIGINAL_ENV));
    $required = ['APP_KEY', 'TUYA_ACCESS_ID', 'TUYA_ACCESS_SECRET', 'TUYA_REGION', 'FACEBOOK_PAGE_ID', 'META_PAGE_ACCESS_TOKEN', 'META_WEBHOOK_VERIFY_TOKEN'];
    foreach ($required as $name) riAssert(is_string($original[$name] ?? null) && $original[$name] !== '', 'original_integration_setting_missing');
    $owners = app(App\Tenancy\Operations\StoreOperationLock::class)->run(RI_STORE, fn () => app(App\Tenancy\Runtime\RuntimeScope::class)->run($store, function ($db) {
        riAssert($db->selectOne('SELECT DATABASE() AS name')->name === RI_DATABASE, 'tenant_selector_changed');
        $ids = [];
        foreach (['smart_homes', 'smart_home_tuya_users', 'smart_devices'] as $table) {
            if ($db->getSchemaBuilder()->hasTable($table)) foreach ($db->table($table)->distinct()->pluck('user_id') as $id) {
                riAssert(preg_match('/^[1-9][0-9]{0,17}$/D', (string) $id) === 1, 'invalid_smart_home_owner'); $ids[(string) $id] = true;
            }
        }
        $result = array_keys($ids); sort($result, SORT_NUMERIC); return $result;
    }));
    $logins = [];
    foreach ($owners as $id) { $uid = 'doctorbike_user_'.$id; $logins[(string) $id] = ['uid' => $uid, 'password' => hash_hmac('sha256', $uid, $original['APP_KEY'])]; }
    $settings = [
        'tuya' => ['access_id' => $original['TUYA_ACCESS_ID'], 'access_secret' => $original['TUYA_ACCESS_SECRET'], 'region' => $original['TUYA_REGION'], 'country_code' => $original['TUYA_COUNTRY_CODE'] ?? '970', 'uid_logins' => $logins],
        'meta' => ['page_id' => $original['FACEBOOK_PAGE_ID'], 'page_access_token' => $original['META_PAGE_ACCESS_TOKEN'], 'app_secret' => '', 'verify_token' => $original['META_WEBHOOK_VERIFY_TOKEN'],
            'receive_mode' => 'poll', 'api_version' => $original['META_API_VERSION'] ?? $original['WHATSAPP_API_VERSION'] ?? 'v25.0',
            'app_mode' => $original['META_APP_MODE'] ?? (filter_var($original['META_APP_PUBLISHED'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 'live' : 'development'),
            'app_published' => filter_var($original['META_APP_PUBLISHED'] ?? false, FILTER_VALIDATE_BOOLEAN)],
    ];
    if (!empty($original['INSTAGRAM_BUSINESS_ACCOUNT_ID'])) $settings['meta']['instagram_business_account_id'] = $original['INSTAGRAM_BUSINESS_ACCOUNT_ID'];
    $bindings = app(App\Tenancy\Runtime\IntegrationConnections::class);
    foreach ($settings as $provider => $values) $bindings->validate($provider, $values);
    if ($input['action'] === 'diagnose') {
        $bound = $bindings->require(RI_STORE, 'meta');
        riAssert($bound === $settings['meta'], 'bound_meta_settings_changed');
        $checks = [];
        foreach (['account', 'instagram_account', 'facebook', 'instagram'] as $kind) {
            if (str_starts_with($kind, 'instagram') && empty($bound['instagram_business_account_id'])) continue;
            $account = in_array($kind, ['account', 'instagram_account'], true);
            $id = $kind === 'instagram_account' ? $bound['instagram_business_account_id'] : $bound['page_id'];
            $query = $account ? ['fields' => 'id'] : ['platform' => $kind === 'facebook' ? 'MESSENGER' : 'INSTAGRAM', 'fields' => 'id,participants,updated_time,messages.limit(1){id,message,created_time,from,to,attachments}', 'limit' => 1];
            $path = $kind === 'account' ? 'me' : $id.($account ? '' : '/conversations');
            try {
                $response = Illuminate\Support\Facades\Http::withToken($bound['page_access_token'])->acceptJson()->connectTimeout(3)->timeout(8)->withoutRedirecting()
                    ->get('https://graph.facebook.com/'.$bound['api_version'].'/'.$path, $query);
                $ok = $response->successful() && strlen($response->body()) < 1048576;
                if ($account) $ok = $ok && (string) $response->json('id') === $id;
                else $ok = $ok && is_array($response->json('data'));
                $code = $response->json('error.code');
                $message = (string) $response->json('error.message', '');
                $checks[$kind] = ['ok' => $ok, 'http_status' => $response->status(), 'provider_error_code' => is_int($code) ? $code : null,
                    'needs_page_read_engagement' => str_contains($message, 'pages_read_engagement'),
                    'unsupported_field' => str_contains($message, 'nonexisting field') || str_contains($message, 'Unknown field')];
            } catch (Throwable) { $checks[$kind] = ['ok' => false, 'transport_failed' => true]; }
        }
        ob_end_clean(); echo json_encode(['action' => 'diagnose', 'store_id' => RI_STORE, 'checks' => $checks, 'provider_writes' => false, 'database_writes' => false, 'original_files_changed' => false], JSON_THROW_ON_ERROR).PHP_EOL; exit;
    }
    $where = ['store_id' => RI_STORE, 'environment' => config('platform_runtime.environment')];
    $before = $central->table('platform_integration_connections')->where($where)->whereIn('provider', ['tuya', 'meta'])->orderBy('provider')->get()->map(fn ($row) => (array) $row)->all();
    // HMAC binds the private review to the source settings without exposing token hashes.
    $review = hash_hmac('sha256', json_encode([$manifest, $settings, $before], JSON_THROW_ON_ERROR), config('app.key'));
    $report = ['action' => $input['action'], 'store_id' => RI_STORE, 'providers' => ['tuya', 'meta'], 'uid_bindings' => count($logins), 'instagram_configured' => isset($settings['meta']['instagram_business_account_id']), 'receive_mode' => 'poll', 'review' => $review, 'original_database_opened' => false, 'original_files_changed' => false, 'provider_requests' => false, 'applied' => false];
    if ($input['action'] === 'apply') {
        riAssert(is_string($input['review'] ?? null) && hash_equals($review, $input['review']), 'binding_review_changed');
        $backup = RI_ROOT.'/shared/integrations-before-'.bin2hex(random_bytes(12)).'.json';
        $stream = fopen($backup, 'x'); riAssert(is_resource($stream), 'binding_backup_failed');
        $bytes = json_encode(['store_id' => RI_STORE, 'rows' => $before, 'review' => $review], JSON_THROW_ON_ERROR);
        riAssert(fwrite($stream, $bytes) === strlen($bytes), 'binding_backup_failed'); fclose($stream); chmod($backup, 0600);
        $central->transaction(function () use ($central, $where, $before, $settings, $bindings) {
            $locked = $central->table('platform_integration_connections')->where($where)->whereIn('provider', ['tuya', 'meta'])->orderBy('provider')->lockForUpdate()->get()->map(fn ($row) => (array) $row)->all();
            riAssert($locked === $before, 'binding_changed_before_write');
            foreach ($settings as $provider => $values) $bindings->save(RI_STORE, $provider, $values, true);
        });
        $report['applied'] = true; $report['backup'] = $backup;
    }
    riAssert(!app(App\Tenancy\TenantContext::class)->active(), 'tenant_context_not_cleared');
    ob_end_clean(); echo json_encode($report, JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    while (ob_get_level()) ob_end_clean();
    echo json_encode(['error' => preg_match('/^[a-z_]{1,90}$/D', $error->getMessage()) ? $error->getMessage() : 'integration_reuse_failed', 'type' => get_class($error)]).PHP_EOL; exit(3);
}
