<?php
declare(strict_types=1);
const MS_ROOT = '/home/u227071417/retail-platform-staging';
const MS_STORE = '11111111-1111-4111-8111-111111111111';
function msAssert(bool $ok, string $code): void { if (!$ok) throw new RuntimeException($code); }
function msRead(string $path): string { msAssert(is_file($path) && !is_link($path), 'regular_meta_file_required'); return file_get_contents($path); }
function msOpenSql5Current(array $input): array {
    msAssert(PHP_SAPI === 'cli', 'cli_only'); umask(0077); ini_set('display_errors', '0'); ob_start();
    $manifest = $input['release']; $release = $manifest['private_release'] ?? '';
    msAssert(in_array($input['action'] ?? '', ['preview'], true), 'explicit_meta_action_required');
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
    msAssert($store->database_name === 'u227071417_rp_drbike_next' && $store->slug === 'store-a', 'meta_store_binding_changed');
    $snapshot = $input['snapshot'] ?? [];
    msAssert(($snapshot['source_sha256'] ?? '') === 'b67bb5f05e2735ae047367099687720f9fb2f8f38f4ee815d2d4f34ffa4f51ab', 'original_copy_manifest_required');
    $profile = $store->connection_config;
    msAssert($profile['database'] === $store->database_name && $profile['username'] === $store->database_name && $profile['host'] === 'localhost', 'audit_tenant_profile_changed');
    $tenant = new PDO('mysql:host=localhost;dbname='.$store->database_name.';charset=utf8mb4', $profile['username'], $profile['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    msAssert($tenant->query('SELECT DATABASE()')->fetchColumn() === $store->database_name, 'audit_tenant_selector_changed');
    $identity = $tenant->query('SELECT resource_uuid,store_uuid FROM _retail_platform_identity')->fetchAll(PDO::FETCH_ASSOC);
    msAssert(count($identity) === 1 && $identity[0]['store_uuid'] === MS_STORE && $identity[0]['resource_uuid'] === $claim['databases']['doctor_bike_preview']['resource_uuid'], 'audit_tenant_claim_changed');
    return compact('tenant','profile','release','env','claim','db','store','snapshot');
}
if (defined('SQL5_CURRENT_LIBRARY_ONLY')) return;
try {
    extract(msOpenSql5Current($envelope['payload']),EXTR_SKIP);
    $changed = []; $checked = 0; $separate = [];
    $tenant->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
    try {
        foreach ($snapshot['tables'] as $table => $spec) {
            msAssert(preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $table) === 1, 'audit_table_identifier_invalid');
            if (preg_match('/^(?:online_store_|social_|notification_|admin_notification|admin_device_tokens$|employee_notification|support_|app_settings$|personal_access_tokens$|sessions$|jobs$|failed_jobs$|migrations$|password_reset)/D', $table)) {
                $separate[] = $table; continue;
            }
            $rows = (int) $tenant->query('SELECT COUNT(*) FROM `'.$table.'`')->fetchColumn();
            $different = [];
            foreach ($spec['numeric_sums'] ?? [] as $column => $sum) {
                msAssert(preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $column) === 1 && is_string($sum) && preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/D', $sum) === 1, 'audit_numeric_spec_invalid');
                $same = (int) $tenant->query('SELECT COALESCE(SUM(`'.$column.'`),0)=CAST('.$tenant->quote($sum).' AS DECIMAL(65,20)) FROM `'.$table.'`')->fetchColumn();
                if ($same !== 1) $different[] = $column;
            }
            if ($rows !== $spec['rows'] || $different) $changed[] = ['table' => $table, 'baseline_rows' => $spec['rows'], 'current_rows' => $rows, 'changed_numeric_columns' => $different];
            $checked++;
        }
    } finally { $tenant->exec('ROLLBACK'); }
    ob_end_clean(); echo json_encode(['action' => 'sql5_current_copy_aggregate_audit', 'store_id' => MS_STORE, 'tables_checked' => $checked,
        'changed_tables' => $changed, 'separate_reconciliation_tables' => $separate, 'database_writes' => false, 'original_accessed' => false,
        'comparison_scope' => 'Row counts and exact decimal sums only; equal aggregates do not prove identical individual rows.'], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    while (ob_get_level()) ob_end_clean();
    echo json_encode(['error' => preg_match('/^[a-z_]{1,90}$/D', $error->getMessage()) ? $error->getMessage() : 'refresh_current_audit_failed', 'type' => get_class($error)]).PHP_EOL; exit(3);
}
