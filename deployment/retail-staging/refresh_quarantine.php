<?php
declare(strict_types=1);

const FQ_ROOT = '/home/u227071417/retail-platform-staging';
const FQ_DATABASE = 'u227071417_rp_drbike_next';
const FQ_MIGRATIONS = ['2026_11_20_000001_complete_tenant_baseline_columns', '2026_11_20_100000_create_inventory_web_portal', '2026_11_22_000001_create_online_store_customer_sessions', '2026_11_22_000002_create_online_store_customer_cart_lines', '2026_11_22_000003_create_online_store_customer_checkout_quotes', '2026_11_22_000004_create_online_store_customer_support_requests', '2026_11_22_000005_create_online_store_customer_address_requests', '2026_11_22_000006_create_online_store_customer_recovery', '2026_11_22_000007_create_online_store_customer_cancellations', '2026_11_23_000001_create_online_store_customer_review_requests', '2026_11_23_000002_add_storefront_public_information', '2026_11_23_000003_add_minimum_sale_quantity_to_store_listings', '2026_11_23_000004_create_storefront_cart_merge_receipts', '2026_11_23_000005_add_storefront_sale_policy', '2026_11_23_000006_add_coupon_pricing_snapshot', '2026_11_23_000007_add_partner_address_shiply_mode', '2026_11_23_000008_create_online_store_customer_images', '2026_11_23_000009_create_storefront_engagement_receipts', '2026_11_28_000001_add_is_paused_to_employee_tasks', '2026_11_29_000001_create_employee_attendance_requests_table', '2026_11_29_000002_create_employee_operation_requests_table', '2026_11_29_000003_create_employee_push_outbox_table', '2026_11_29_000004_create_employee_identity_outbox_table', '2026_12_02_000001_create_platform_mail_outbox_table'];
function fqAssert(bool $ok, string $code): void { if (!$ok) throw new RuntimeException($code); }
function fqSave(string $path, array $value): void {
    fqAssert(!is_link($path) && !file_exists($path), 'new_refresh_receipt_required');
    $bytes = json_encode($value, JSON_THROW_ON_ERROR); $stream = fopen($path, 'x');
    fqAssert(is_resource($stream) && fwrite($stream, $bytes) === strlen($bytes), 'refresh_receipt_failed');
    fclose($stream); chmod($path, 0600);
}
function fqConnect(array $profile): PDO {
    return new PDO('mysql:host=localhost;dbname='.FQ_DATABASE.';charset=utf8mb4', FQ_DATABASE, $profile['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_TIMEOUT => 15]);
}
function fqVerify(PDO $db, array $manifest, bool $adapted = false): array {
    $names = $db->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM);
    fqAssert(array_filter($names, fn ($row) => $row[1] !== 'BASE TABLE') === [], 'refresh_views_denied');
    $names = array_column($names, 0); sort($names); $expected = array_keys($manifest['tables']); sort($expected);
    fqAssert($adapted ? array_diff($expected, $names) === [] : $names === $expected, 'refresh_table_set_changed'); $rows = 0;
    foreach ($manifest['tables'] as $table => $spec) {
        $GLOBALS['fqVerificationTable'] = $table;
        if ($adapted && $table === 'migrations') continue;
        fqAssert(preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $table) === 1, 'refresh_table_identifier_invalid');
        $columns = $db->query('SHOW COLUMNS FROM `'.$table.'`')->fetchAll(PDO::FETCH_COLUMN);
        $originalColumns = $spec['columns'];
        if ($adapted) foreach (['maintenance' => ['reciept_time', 'receipt_time'], 'pictures' => ['img', 'file']] as $name => [$old, $current]) {
            if ($table === $name && !in_array($old, $columns, true) && in_array($old, $originalColumns, true)) $originalColumns = array_map(fn ($c) => $c === $old ? $current : $c, $originalColumns);
        }
        fqAssert($adapted ? array_diff($originalColumns, $columns) === [] : $columns === $originalColumns, 'refresh_columns_changed');
        $count = (int) $db->query('SELECT COUNT(*) FROM `'.$table.'`')->fetchColumn();
        fqAssert($count === $spec['rows'], 'refresh_row_count_changed'); $rows += $count;
        $parts = [];
        foreach ($spec['numeric_sums'] ?? [] as $column => $sum) {
            fqAssert(in_array($column, $columns, true) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $column) === 1
                && is_string($sum) && preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/D', $sum) === 1, 'refresh_numeric_spec_invalid');
            $parts[] = '(COALESCE(SUM(`'.$column.'`),0)=CAST('.$db->quote($sum).' AS DECIMAL(65,20)))';
        }
        if ($parts) fqAssert(!in_array(false, array_map(fn ($v) => (int) $v === 1, $db->query('SELECT '.implode(',', $parts).' FROM `'.$table.'`')->fetch(PDO::FETCH_NUM)), true), 'refresh_numeric_totals_changed');
        $indexes = array_values(array_unique(array_column($db->query('SHOW INDEX FROM `'.$table.'`')->fetchAll(PDO::FETCH_ASSOC), 'Key_name'))); sort($indexes);
        $expectedIndexes = $spec['index_names']; sort($expectedIndexes); fqAssert($adapted ? array_diff($expectedIndexes, $indexes) === [] : $indexes === $expectedIndexes, 'refresh_indexes_changed');
        $foreign = $db->prepare('SELECT CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=? AND TABLE_NAME=?');
        $foreign->execute([FQ_DATABASE, $table]); $keys = $foreign->fetchAll(PDO::FETCH_COLUMN); sort($keys);
        $expectedKeys = $spec['foreign_key_names']; sort($expectedKeys); fqAssert($keys === $expectedKeys, 'refresh_foreign_keys_changed');
    }
    return ['table_count' => count($names), 'rows' => $rows, 'all_counts_verified' => true, 'exact_numeric_totals_verified' => true, 'schema_keys_verified' => true];
}
if (defined('FQ_LIBRARY_ONLY')) return;
try {
    fqAssert(PHP_SAPI === 'cli', 'cli_only'); umask(0077); ini_set('display_errors', '0'); ini_set('log_errors', '0');
    $input = json_decode(stream_get_contents(STDIN), true, 64, JSON_THROW_ON_ERROR);
    $action = $input['action'] ?? ''; fqAssert(in_array($action, ['preflight', 'import', 'verify', 'schema-plan', 'schema-apply'], true), 'refresh_action_invalid');
    $profile = $input['database'] ?? [];
    fqAssert(($profile['name'] ?? '') === FQ_DATABASE && ($profile['username'] ?? '') === FQ_DATABASE && is_string($profile['password'] ?? null) && $profile['password'] !== '', 'independent_refresh_database_required');
    $plan = $input['plan'] ?? []; $manifest = $input['snapshot'] ?? [];
    fqAssert(($plan['purpose'] ?? '') === 'reviewed_final_refresh' && ($plan['target_database'] ?? '') === FQ_DATABASE && ($manifest['purpose'] ?? '') === 'quarantined_legacy_snapshot'
        && preg_match('/^[a-f0-9]{64}$/D', $manifest['source_sha256'] ?? '') === 1 && $plan['source_sha256'] === $manifest['source_sha256'] && $plan['previous_source_sha256'] !== $manifest['source_sha256'], 'validated_refresh_plan_required');
    fqAssert(realpath(FQ_ROOT.'/shared') === FQ_ROOT.'/shared', 'private_refresh_root_changed');
    $release = $input['release']['private_release'] ?? '';
    fqAssert(preg_match('~^'.preg_quote(FQ_ROOT, '~').'/releases/[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}-[a-f0-9]{8}$~D', $release) === 1 && realpath($release) === $release, 'refresh_release_invalid');
    fqAssert(json_decode(file_get_contents($release.'/staging-release.json'), true, 64, JSON_THROW_ON_ERROR) === $input['release']
        && json_decode(file_get_contents(FQ_ROOT.'/shared/active-release.json'), true, 64, JSON_THROW_ON_ERROR)['release'] === basename($release), 'refresh_release_changed');
    require $release.'/vendor/autoload.php';
    $env = Dotenv\Dotenv::parse(file_get_contents($release.'/.env'));
    fqAssert(($env['PLATFORM_DB_DATABASE'] ?? '') === 'u227071417_rp_central' && ($env['PLATFORM_DB_USERNAME'] ?? '') === 'u227071417_rp_central' && ($env['DB_DATABASE'] ?? '') === 'retail_unscoped_forbidden', 'isolated_refresh_environment_required');
    $central = new PDO('mysql:host=localhost;dbname=u227071417_rp_central;charset=utf8mb4', 'u227071417_rp_central', $env['PLATFORM_DB_PASSWORD'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $query = $central->prepare('SELECT COUNT(*) FROM stores WHERE database_name=?'); $query->execute([FQ_DATABASE]); fqAssert((int) $query->fetchColumn() === 0, 'refresh_target_already_bound');
    $query = $central->prepare('SELECT COUNT(*) FROM tenant_database_resources WHERE database_name=?'); $query->execute([FQ_DATABASE]); fqAssert((int) $query->fetchColumn() === 0, 'refresh_target_managed_requires_review');
    $directory = FQ_ROOT.'/shared/refresh-'.substr($manifest['source_sha256'], 0, 24);
    fqAssert(realpath($directory) === $directory && !is_link($directory), 'private_refresh_directory_required');
    $db = fqConnect($profile); fqAssert($db->query('SELECT DATABASE()')->fetchColumn() === FQ_DATABASE, 'refresh_database_changed');
    foreach ($db->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN) as $grant) {
        $grant = str_replace(['\\_', '\\%'], ['_', '%'], $grant);
        fqAssert(preg_match('~^GRANT USAGE ON \*\.\* TO ~i', $grant) === 1 || preg_match('~ ON `'.FQ_DATABASE.'`\.\* TO ~i', $grant) === 1, 'refresh_account_not_confined');
    }
    foreach (['TRIGGERS' => 'TRIGGER_SCHEMA', 'EVENTS' => 'EVENT_SCHEMA', 'ROUTINES' => 'ROUTINE_SCHEMA'] as $table => $column) {
        $query = $db->prepare('SELECT COUNT(*) FROM information_schema.'.$table.' WHERE '.$column.'=?'); $query->execute([FQ_DATABASE]);
        fqAssert((int) $query->fetchColumn() === 0, 'refresh_programs_denied');
    }
    $tables = $db->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM);
    $review = hash('sha256', json_encode([$plan, $manifest, FQ_DATABASE], JSON_THROW_ON_ERROR));
    $report = ['action' => $action, 'database' => FQ_DATABASE, 'review' => $review, 'empty' => $tables === [], 'original_database_opened' => false, 'active_database_changed' => false, 'application_binding_changed' => false];
    if ($action === 'preflight') { echo json_encode($report).PHP_EOL; exit($tables === [] ? 0 : 2); }
    if (str_starts_with($action, 'schema-')) {
        fqAssert(is_file($directory.'/import-complete.json') && !is_link($directory.'/import-complete.json'), 'verified_refresh_import_required');
        $import = json_decode(file_get_contents($directory.'/import-complete.json'), true, 64, JSON_THROW_ON_ERROR);
        fqAssert(($import['review'] ?? null) === $review && ($import['all_counts_verified'] ?? false) === true, 'refresh_import_receipt_changed');
        $sources = $input['migrations'] ?? []; fqAssert(array_keys($sources) === FQ_MIGRATIONS, 'refresh_migrations_not_reviewed');
        foreach ($sources as $name => $hash) fqAssert(is_file($release.'/database/migrations/'.$name.'.php') && !is_link($release.'/database/migrations/'.$name.'.php') && hash_file('sha256', $release.'/database/migrations/'.$name.'.php') === $hash, 'refresh_migration_source_changed');
        $ran = $db->query('SELECT migration FROM migrations ORDER BY migration')->fetchAll(PDO::FETCH_COLUMN);
        fqAssert(array_diff($manifest['migrations'], $ran) === [], 'refresh_migration_history_lost');
        $pending = array_values(array_diff(FQ_MIGRATIONS, $ran));
        $schemaReview = hash('sha256', json_encode([$review, $sources, $ran], JSON_THROW_ON_ERROR));
        $schemaReport = $report + ['schema_review' => $schemaReview, 'pending_migrations' => $pending, 'schema_applied' => false];
        if ($action === 'schema-plan') { echo json_encode($schemaReport, JSON_THROW_ON_ERROR).PHP_EOL; exit; }
        fqAssert(is_string($input['review'] ?? null) && hash_equals($schemaReview, $input['review']), 'refresh_schema_review_changed');
        if (is_file($directory.'/schema-complete.json')) {
            fqAssert($pending === [], 'completed_refresh_schema_changed');
            echo json_encode(array_replace($schemaReport, fqVerify($db, $manifest, true), ['schema_applied' => true]), JSON_THROW_ON_ERROR).PHP_EOL; exit;
        }
        fqAssert(!is_file($directory.'/schema-started.json'), 'partial_refresh_schema_requires_review');
        fqVerify($db, $manifest);
        fqSave($directory.'/schema-started.json', $schemaReport);
        $container = new Illuminate\Container\Container;
        Illuminate\Support\Facades\Facade::setFacadeApplication($container);
        $connection = new Illuminate\Database\MySqlConnection($db, FQ_DATABASE, '', ['name' => 'refresh-quarantine', 'driver' => 'mysql']);
        $schema = $connection->getSchemaBuilder();
        $schema->blueprintResolver(fn ($connection, $table, $callback) => new Illuminate\Database\Schema\Blueprint($connection, $table, $callback));
        Illuminate\Support\Facades\Schema::swap($schema); Illuminate\Support\Facades\DB::swap($connection);
        $batch = (int) $db->query('SELECT MAX(batch) FROM migrations')->fetchColumn() + 1;
        foreach ($pending as $name) {
            (require $release.'/database/migrations/'.$name.'.php')->up();
            $query = $db->prepare('INSERT INTO migrations(migration,batch) VALUES(?,?)'); $query->execute([$name, $batch]);
        }
        $result = array_replace($schemaReport, fqVerify($db, $manifest, true), ['schema_applied' => true, 'pending_migrations' => [], 'completed_at' => gmdate(DATE_ATOM)]);
        fqSave($directory.'/schema-complete.json', $result); echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL; exit;
    }
    if ($action === 'verify') { echo json_encode($report + fqVerify($db, $manifest), JSON_THROW_ON_ERROR).PHP_EOL; exit; }
    fqAssert($tables === [] && is_string($input['review'] ?? null) && hash_equals($review, $input['review']), 'empty_reviewed_refresh_required');
    $archive = $directory.'/validated.sql.gz';
    fqAssert(is_file($archive) && !is_link($archive) && filesize($archive) === $manifest['gzip_bytes'] && hash_file('sha256', $archive) === $manifest['gzip_sha256'], 'refresh_archive_changed');
    $stream = gzopen($archive, 'rb'); fqAssert(is_resource($stream), 'refresh_archive_unavailable'); $hash = hash_init('sha256'); $bytes = 0;
    while (!gzeof($stream)) { $chunk = gzread($stream, 1048576); fqAssert(is_string($chunk), 'refresh_archive_read_failed'); $bytes += strlen($chunk); fqAssert($bytes <= $manifest['canonical_bytes'], 'refresh_archive_size_changed'); hash_update($hash, $chunk); }
    gzclose($stream); fqAssert($bytes === $manifest['canonical_bytes'] && hash_final($hash) === $manifest['canonical_sha256'], 'refresh_canonical_changed');
    fqAssert(is_executable('/usr/bin/mariadb'), 'mariadb_client_required');
    fqSave($directory.'/import-started.json', $report + ['source_sha256' => $manifest['source_sha256'], 'started_at' => gmdate(DATE_ATOM)]);
    $defaults = $directory.'/client.cnf'; fqAssert(!file_exists($defaults) && !is_link($defaults), 'new_refresh_client_file_required');
    $escape = fn ($v) => str_replace(['\\', '"', "\n", "\r"], ['\\\\', '\\"', '\\n', '\\r'], $v);
    $stream = fopen($defaults, 'x'); fqAssert(is_resource($stream), 'refresh_client_file_failed');
    $configuration = "[client]\nhost=localhost\nuser=\"".FQ_DATABASE."\"\npassword=\"".$escape($profile['password'])."\"\n";
    fqAssert(fwrite($stream, $configuration) === strlen($configuration), 'refresh_client_file_failed'); fclose($stream); chmod($defaults, 0600);
    try {
        $process = proc_open(['/usr/bin/mariadb', '--defaults-file='.$defaults, '--binary-mode=1', '--local-infile=0', '--skip-reconnect', '--database='.FQ_DATABASE],
            [0 => ['pipe', 'r'], 1 => ['file', $directory.'/import-output.private', 'a'], 2 => ['file', $directory.'/import-error.private', 'a']], $pipes);
        fqAssert(is_resource($process), 'refresh_import_process_failed'); $stream = gzopen($archive, 'rb');
        try {
            while (!gzeof($stream)) { $chunk = gzread($stream, 1048576); fqAssert(is_string($chunk), 'refresh_stream_read_failed'); $offset = 0;
                while ($offset < strlen($chunk)) { $written = @fwrite($pipes[0], substr($chunk, $offset)); fqAssert(is_int($written) && $written > 0, 'refresh_stream_write_failed'); $offset += $written; }
            }
        } finally { gzclose($stream); fclose($pipes[0]); }
        fqAssert(proc_close($process) === 0, 'refresh_import_failed');
    } finally { unlink($defaults); }
    $result = array_replace($report, fqVerify(fqConnect($profile), $manifest), ['empty' => false, 'import_completed_at' => gmdate(DATE_ATOM)]);
    fqSave($directory.'/import-complete.json', $result); echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    $code = preg_match('/^[a-z_]{1,90}$/D', $error->getMessage()) ? $error->getMessage() : 'refresh_quarantine_failed';
    echo json_encode(['error' => $code, 'type' => get_class($error), 'active_database_changed' => false]).PHP_EOL; exit(3);
}
