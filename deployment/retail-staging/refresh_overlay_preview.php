<?php
declare(strict_types=1);

const RP_ROOT = '/home/u227071417/retail-platform-staging';
const RP_STORE = '11111111-1111-4111-8111-111111111111';
const RP_OLD = 'u227071417_rp_drbike_new';
const RP_NEXT = 'u227071417_rp_drbike_next';
const RP_SOURCE = 'b67bb5f05e2735ae047367099687720f9fb2f8f38f4ee815d2d4f34ffa4f51ab';
function rpAssert(bool $condition, string $code): void { if (!$condition) throw new RuntimeException($code); }
function rpJson(string $path): array {
    rpAssert(is_file($path) && !is_link($path), 'regular_review_file_required');
    return json_decode(file_get_contents($path), true, 128, JSON_THROW_ON_ERROR);
}
function rpConnect(string $name, string $password): PDO {
    rpAssert(in_array($name, [RP_OLD, RP_NEXT, 'u227071417_rp_central'], true), 'review_database_denied');
    $db = new PDO('mysql:host=localhost;dbname='.$name.';charset=utf8mb4', $name, $password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    rpAssert($db->query('SELECT DATABASE()')->fetchColumn() === $name, 'review_database_changed');
    return $db;
}
function rpSelect(PDO $db, string $sql, array $args = []): array {
    $query = $db->prepare($sql); $query->execute($args); return $query->fetchAll(PDO::FETCH_ASSOC);
}
function rpCompare(PDO $old, PDO $next, string $table): array {
    rpAssert(preg_match('/^[a-z][a-z0-9_]*$/D', $table) === 1, 'review_table_denied');
    $left = $old->query('SHOW COLUMNS FROM `'.$table.'`')->fetchAll(PDO::FETCH_COLUMN);
    $right = $next->query('SHOW COLUMNS FROM `'.$table.'`')->fetchAll(PDO::FETCH_COLUMN);
    $columns = array_values(array_intersect($left, $right));
    $counts = ['current_rows' => (int) $old->query('SELECT COUNT(*) FROM `'.$table.'`')->fetchColumn(),
        'incoming_rows' => (int) $next->query('SELECT COUNT(*) FROM `'.$table.'`')->fetchColumn(),
        'current_only_columns' => array_values(array_diff($left, $right)),
        'incoming_only_columns' => array_values(array_diff($right, $left))];
    if (!in_array('id', $columns, true)) return $counts + ['row_comparison' => 'no_id_requires_natural_key_review'];
    foreach ($columns as $column) rpAssert(preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $column) === 1, 'review_column_denied');
    $selection = '`'.implode('`,`', $columns).'`'; $hashes = []; $leftHash = hash_init('sha256'); $rightHash = hash_init('sha256');
    $query = $old->query('SELECT '.$selection.' FROM `'.$table.'` ORDER BY id');
    while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
        $bytes = json_encode($row, JSON_THROW_ON_ERROR); $hashes[(string) $row['id']] = hash('sha256', $bytes);
        hash_update($leftHash, strlen($bytes).':'.$bytes);
    }
    $changed = 0; $incomingOnly = 0; $same = 0; $changedColumns = []; $settingKeys = [];
    $query = $next->query('SELECT '.$selection.' FROM `'.$table.'` ORDER BY id');
    while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
        $bytes = json_encode($row, JSON_THROW_ON_ERROR); hash_update($rightHash, strlen($bytes).':'.$bytes);
        $id = (string) $row['id'];
        if (!isset($hashes[$id])) $incomingOnly++;
        else {
            if (hash_equals($hashes[$id], hash('sha256', $bytes))) $same++;
            else {
                $changed++;
                if (in_array($table, ['users', 'products', 'app_settings', 'online_store_banners', 'online_store_categories', 'online_store_media_presentations', 'online_store_popup_campaigns', 'social_contacts'], true)) {
                    $before = rpSelect($old, 'SELECT '.$selection.' FROM `'.$table.'` WHERE id=?', [$id])[0];
                    foreach ($columns as $column) if ($before[$column] !== $row[$column]) $changedColumns[$column] = ($changedColumns[$column] ?? 0) + 1;
                    if ($table === 'app_settings' && preg_match('/^[a-zA-Z0-9_.-]{1,100}$/D', $row['key'])) $settingKeys[] = $row['key'];
                }
            }
            unset($hashes[$id]);
        }
    }
    // No row values or reusable per-row password fingerprints leave the server.
    return $counts + ['equal_common_rows' => $same, 'different_common_rows' => $changed,
        'current_only_rows' => count($hashes), 'incoming_only_rows' => $incomingOnly,
        'changed_column_counts' => $changedColumns, 'different_setting_keys' => $settingKeys,
        'review_fingerprint' => hash('sha256', hash_final($leftHash).hash_final($rightHash))];
}
function rpOpenReview(array $input): array {
    rpAssert(PHP_SAPI === 'cli', 'cli_only'); ini_set('display_errors', '0'); ini_set('log_errors', '0');
    rpAssert(($input['action'] ?? '') === 'preview', 'read_only_review_required');
    $credential = $input['database'] ?? [];
    rpAssert(($credential['name'] ?? '') === RP_NEXT && ($credential['username'] ?? '') === RP_NEXT
        && is_string($credential['password'] ?? null) && $credential['password'] !== '', 'independent_review_credentials_required');
    $manifest = $input['release']; $release = $manifest['private_release'] ?? '';
    rpAssert(preg_match('~^'.preg_quote(RP_ROOT, '~').'/releases/[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}-[a-f0-9]{8}$~D', $release) === 1
        && realpath($release) === $release && realpath(RP_ROOT.'/shared') === RP_ROOT.'/shared', 'review_scope_changed');
    rpAssert(rpJson($release.'/staging-release.json') === $manifest
        && (rpJson(RP_ROOT.'/shared/active-release.json')['release'] ?? '') === basename($release), 'review_release_changed');
    $directory = RP_ROOT.'/shared/refresh-'.substr(RP_SOURCE, 0, 24);
    rpAssert(realpath($directory) === $directory, 'review_refresh_directory_changed');
    $receipt = rpJson($directory.'/schema-complete.json');
    rpAssert(($receipt['schema_applied'] ?? false) === true && ($receipt['all_counts_verified'] ?? false) === true
        && ($receipt['database'] ?? '') === RP_NEXT, 'verified_incoming_schema_required');
    require $release.'/vendor/autoload.php'; $env = Dotenv\Dotenv::parse(file_get_contents($release.'/.env'));
    rpAssert(($env['PLATFORM_DB_DATABASE'] ?? '') === 'u227071417_rp_central' && ($env['PLATFORM_DB_USERNAME'] ?? '') === 'u227071417_rp_central'
        && ($env['DB_DATABASE'] ?? '') === 'retail_unscoped_forbidden' && ($env['PLATFORM_MODE'] ?? '') === 'platform', 'isolated_review_environment_required');
    $central = rpConnect('u227071417_rp_central', $env['PLATFORM_DB_PASSWORD']);
    $central->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
    $claim = rpJson(RP_ROOT.'/shared/database-claim.json');
    rpAssert(rpSelect($central, 'SELECT resource_uuid FROM _retail_platform_identity') === [['resource_uuid' => $claim['databases']['central']['resource_uuid']]], 'review_central_claim_changed');
    $store = rpSelect($central, 'SELECT database_name,connection_config FROM stores WHERE id=?', [RP_STORE]);
    rpAssert(count($store) === 1 && $store[0]['database_name'] === RP_OLD, 'review_active_binding_changed');
    rpAssert(rpSelect($central, 'SELECT id FROM stores WHERE database_name=?', [RP_NEXT]) === []
        && rpSelect($central, 'SELECT id FROM tenant_database_resources WHERE database_name=?', [RP_NEXT]) === [], 'incoming_target_already_managed');
    $cipher = new Illuminate\Encryption\Encrypter(base64_decode(substr($env['APP_KEY'], 7)), 'AES-256-CBC');
    $profile = json_decode($cipher->decryptString($store[0]['connection_config']), true, 32, JSON_THROW_ON_ERROR);
    rpAssert($profile['database'] === RP_OLD && $profile['username'] === RP_OLD && $profile['host'] === 'localhost', 'review_current_profile_changed');
    $old = rpConnect(RP_OLD, $profile['password']); $next = rpConnect(RP_NEXT, $credential['password']);
    foreach ([$old, $next] as $db) $db->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
    rpAssert(rpSelect($old, 'SELECT resource_uuid,store_uuid FROM _retail_platform_identity') === [[
        'resource_uuid' => $claim['databases']['doctor_bike_preview']['resource_uuid'], 'store_uuid' => RP_STORE]], 'review_current_marker_changed');
    return compact('old', 'next', 'central', 'release', 'claim', 'directory', 'profile', 'cipher');
}
if (defined('RP_LIBRARY_ONLY')) return;
try {
    extract(rpOpenReview($envelope['payload'] ?? []), EXTR_SKIP);
    $oldTables = $old->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_KEY_PAIR);
    $nextTables = $next->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_KEY_PAIR);
    $review = []; $blockers = [];
    foreach (array_keys($oldTables) as $table) {
        if (!in_array($table, ['users', 'customers', 'products', 'app_settings', 'employee_operation_requests', 'employee_push_outbox', 'employee_identity_outbox', 'platform_mail_outbox'], true)
            && !preg_match('/^(?:online_store_|social_|notification_|inventory_web_)/D', $table)) continue;
        rpAssert($oldTables[$table] === 'BASE TABLE', 'review_views_denied');
        if (!isset($nextTables[$table])) { $review[$table] = ['current_rows' => (int) $old->query('SELECT COUNT(*) FROM `'.$table.'`')->fetchColumn(), 'missing_incoming_table' => true]; continue; }
        rpAssert($nextTables[$table] === 'BASE TABLE', 'review_views_denied');
        $review[$table] = rpCompare($old, $next, $table);
        if (in_array($table, ['users', 'customers', 'products'], true) && ($review[$table]['current_only_rows'] ?? 0) > 0) $blockers[] = $table;
    }
    $identities = [];
    foreach (rpSelect($central, "SELECT tenant_user_id,role FROM store_memberships WHERE store_id=? AND status='active' ORDER BY tenant_user_id", [RP_STORE]) as $member) {
        $id = (int) $member['tenant_user_id'];
        $before = rpSelect($old, 'SELECT email,password,type,is_blocked,deleted_at FROM users WHERE id=?', [$id]);
        $after = rpSelect($next, 'SELECT email,password,type,is_blocked,deleted_at FROM users WHERE id=?', [$id]);
        $identities[] = ['tenant_user_id' => $id, 'role' => $member['role'], 'present_in_incoming' => count($after) === 1,
            'email_unchanged' => count($before) === 1 && count($after) === 1 && strtolower(trim($before[0]['email'])) === strtolower(trim($after[0]['email'])),
            'password_unchanged' => count($before) === 1 && count($after) === 1 && hash_equals($before[0]['password'], $after[0]['password']),
            'incoming_eligible' => count($after) === 1 && !$after[0]['is_blocked'] && $after[0]['deleted_at'] === null];
    }
    foreach ([$old, $next, $central] as $db) $db->exec('ROLLBACK');
    echo json_encode(['action' => 'refresh_overlay_preview', 'source_sha256' => RP_SOURCE, 'tables' => $review,
        'membership_review' => $identities, 'current_only_erp_row_blockers' => $blockers,
        'database_writes' => false, 'application_binding_changed' => false, 'original_accessed' => false,
        'review_is_not_a_merge_plan' => true], JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    echo json_encode(['error' => preg_match('/^[a-z_]{1,90}$/D', $error->getMessage()) ? $error->getMessage() : 'refresh_overlay_preview_failed', 'type' => get_class($error)]).PHP_EOL; exit(3);
}
