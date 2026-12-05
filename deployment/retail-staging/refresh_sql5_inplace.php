<?php
declare(strict_types=1);
const S5_SOURCE = '027a66ae9f9e810f55fd0304f132a2b41606199e9bdb596c77c8c43166b4f07b';
const S5_PROTECTED = '/^(?:online_store_|social_|notification_|admin_notification|admin_device_tokens$|employee_notification|support_|app_settings$|users$|personal_access_tokens$|sessions$|jobs$|failed_jobs$|migrations$|password_reset)/D';
function s5Statements(string $archive): Generator {
    $stream = gzopen($archive,'rb'); if (!is_resource($stream)) throw new RuntimeException('sql5_payload_unavailable');
    $quote = null; $escaped = false; $statement = '';
    try {
        while (!gzeof($stream)) {
            $chunk = gzread($stream,65536); if (!is_string($chunk)) throw new RuntimeException('sql5_payload_read_failed');
            for ($i=0,$length=strlen($chunk);$i<$length;$i++) {
                $char = $chunk[$i]; $statement .= $char;
                if ($quote !== null) {
                    if ($escaped) $escaped = false;
                    elseif ($char === '\\' && $quote !== '`') $escaped = true;
                    elseif ($char === $quote) $quote = null;
                } elseif (in_array($char,["'",'"','`'],true)) $quote = $char;
                elseif ($char === ';') { yield trim($statement); $statement = ''; }
                if (strlen($statement) > 16*1024*1024) throw new RuntimeException('sql5_statement_too_large');
            }
        }
        if ($quote !== null || trim($statement) !== '') throw new RuntimeException('sql5_payload_incomplete');
    } finally { gzclose($stream); }
}
function s5InsertTable(string $statement,array $tables): string {
    if (!preg_match('/^INSERT INTO `([a-z][a-z0-9_]*)` \( (.+?) \) VALUES \(/sD',$statement,$match)) throw new RuntimeException('sql5_insert_only_required');
    $table = $match[1];
    if (!isset($tables[$table]) || preg_match(S5_PROTECTED,$table)) throw new RuntimeException('sql5_protected_table_denied');
    $rename = ['maintenance'=>['reciept_time'=>'receipt_time'],'pictures'=>['img'=>'file']][$table] ?? [];
    $columns = array_map(fn($column)=>'`'.($rename[$column] ?? $column).'`',$tables[$table]['columns']);
    if ($match[2] !== implode(' , ',$columns)) throw new RuntimeException('sql5_insert_columns_changed');
    return $table;
}
function s5ForeignState(PDO $db): array {
    $rows = $db->query('SELECT CONSTRAINT_NAME,TABLE_NAME,COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY TABLE_NAME,CONSTRAINT_NAME,ORDINAL_POSITION')->fetchAll(PDO::FETCH_ASSOC);
    $groups = [];
    foreach ($rows as $row) { foreach ($row as $name) msAssert(preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D',$name) === 1,'sql5_foreign_identifier_invalid'); $groups[$row['TABLE_NAME'].':'.$row['CONSTRAINT_NAME']][] = $row; }
    $state = [];
    foreach ($groups as $key=>$columns) {
        $join = []; $nonnull = [];
        foreach ($columns as $column) { $join[] = 'c.`'.$column['COLUMN_NAME'].'`=p.`'.$column['REFERENCED_COLUMN_NAME'].'`'; $nonnull[] = 'c.`'.$column['COLUMN_NAME'].'` IS NOT NULL'; }
        $first = $columns[0];
        $state[$key] = (int)$db->query('SELECT COUNT(*) FROM `'.$first['TABLE_NAME'].'` c LEFT JOIN `'.$first['REFERENCED_TABLE_NAME'].'` p ON '.implode(' AND ',$join).' WHERE '.implode(' AND ',$nonnull).' AND p.`'.$first['REFERENCED_COLUMN_NAME'].'` IS NULL')->fetchColumn();
    }
    return $state;
}
if (defined('S5_LIBRARY_ONLY')) return;
$committed = false; $tenant = null;
try {
    $input = $envelope['payload'] ?? [];
    if (!in_array($input['operation'] ?? '',['preview-inplace','apply-inplace'],true) || ($input['source_frozen'] ?? false) !== true) throw new RuntimeException('explicit_sql5_frozen_refresh_required');
    define('SQL5_CURRENT_LIBRARY_ONLY',true); eval(base64_decode($envelope['current_library'],true));
    extract(msOpenSql5Current($input),EXTR_OVERWRITE);
    function rpAssert(bool $ok,string $code): void { msAssert($ok,$code); }
    define('RP_SOURCE',S5_SOURCE); define('RP_STORE',MS_STORE);
    define('RM_LIBRARY_ONLY',true); eval(base64_decode($envelope['media_library'],true));
    define('FQ_LIBRARY_ONLY',true); eval(base64_decode($envelope['quarantine_library'],true));
    $plan = $input['data_plan']; $incoming = $input['incoming_manifest'];
    msAssert(($plan['purpose'] ?? '') === 'sql5_same_database_core_data' && ($plan['database'] ?? '') === 'u227071417_rp_drbike_next'
        && ($plan['source_sha256'] ?? '') === S5_SOURCE && ($incoming['source_sha256'] ?? '') === S5_SOURCE,'sql5_data_plan_changed');
    $expectedTables = array_filter($incoming['tables'],fn($name)=>!preg_match(S5_PROTECTED,$name),ARRAY_FILTER_USE_KEY);
    msAssert($plan['tables'] === $expectedTables && count($expectedTables) === 243,'sql5_core_table_set_changed');
    $directory = MS_ROOT.'/shared/sql5-inplace-'.substr(S5_SOURCE,0,24);
    msAssert(realpath($directory) === $directory && !is_link($directory),'sql5_inplace_directory_changed');
    $archive = $directory.'/core-data.sql.gz';
    msAssert(!is_link($archive) && is_file($archive) && filesize($archive) === $plan['gzip_bytes'] && hash_file('sha256',$archive) === $plan['gzip_sha256'],'sql5_data_archive_changed');
    $stream = gzopen($archive,'rb'); $hash = hash_init('sha256'); $bytes = 0;
    while (!gzeof($stream)) { $chunk = gzread($stream,1048576); msAssert(is_string($chunk),'sql5_data_read_failed'); $bytes += strlen($chunk); msAssert($bytes <= $plan['data_bytes'],'sql5_data_length_changed'); hash_update($hash,$chunk); }
    gzclose($stream); msAssert($bytes === $plan['data_bytes'] && hash_final($hash) === $plan['data_sha256'],'sql5_data_hash_changed');
    $backupDir = $input['backup_directory'] ?? '';
    msAssert(preg_match('~^'.preg_quote(MS_ROOT,'~').'/shared/sql5-current-backup-[a-f0-9]{24}$~D',$backupDir) === 1 && realpath($backupDir) === $backupDir,'sql5_backup_scope_changed');
    $backup = json_decode(msRead($backupDir.'/backup-receipt.json'),true,128,JSON_THROW_ON_ERROR);
    msAssert(($backup['purpose'] ?? '') === 'same_database_sql5_refresh_backup' && ($backup['database'] ?? '') === 'u227071417_rp_drbike_next'
        && ($backup['source_sha256'] ?? '') === S5_SOURCE && !is_link($backupDir.'/database.sql.gz') && hash_file('sha256',$backupDir.'/database.sql.gz') === $backup['gzip_sha256'],'sql5_verified_backup_required');
    $lockPath = MS_ROOT.'/shared/retail-runtime-push.lock'; msAssert(!is_link($lockPath),'sql5_refresh_lock_linked');
    $runtimeLock = fopen($lockPath,'c'); msAssert($runtimeLock !== false && flock($runtimeLock,LOCK_EX|LOCK_NB),'sql5_refresh_runtime_busy');
    msAssert((int)$db->selectOne('SELECT GET_LOCK(?,5) AS acquired',['retail-store:'.MS_STORE])->acquired === 1,'sql5_refresh_store_busy');
    $state = []; $counts = [];
    msAssert((int)$tenant->query('SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()')->fetchColumn() === 0,'sql5_trigger_review_required');
    foreach ($tenant->query('SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchAll(PDO::FETCH_ASSOC) as $engine) {
        if (isset($expectedTables[$engine['TABLE_NAME']])) msAssert(strtoupper((string)$engine['ENGINE']) === 'INNODB','sql5_transactional_tables_required');
    }
    foreach ($expectedTables as $table=>$spec) {
        msAssert(preg_match('/^[a-z][a-z0-9_]*$/D',$table) === 1,'sql5_table_name_invalid');
        $current = ['rows'=>(int)$tenant->query('SELECT COUNT(*) FROM `'.$table.'`')->fetchColumn(),
            'schema_sha256'=>hash('sha256',$tenant->query('SHOW CREATE TABLE `'.$table.'`')->fetch(PDO::FETCH_NUM)[1]),
            'checksum'=>(string)$tenant->query('CHECKSUM TABLE `'.$table.'` EXTENDED')->fetch(PDO::FETCH_NUM)[1]];
        msAssert($current === ($backup['tables'][$table] ?? null),'sql5_current_changed_since_backup');
        $state[$table] = $current; $counts[$table] = ['before'=>$current['rows'],'after'=>$spec['rows']];
    }
    $namespace = realpath($release.'/storage/app/tenant-files/tenants/'.MS_STORE);
    msAssert(in_array($namespace,[MS_ROOT.'/shared/storage/app/tenant-files/tenants/'.MS_STORE,$release.'/storage/app/tenant-files/tenants/'.MS_STORE],true),'sql5_media_namespace_changed');
    $registryPath = $namespace.'/imported-media.json'; $registry = json_decode(msRead($registryPath),true,128,JSON_THROW_ON_ERROR); $registryHash = hash_file('sha256',$registryPath);
    $reviewPlan = ['source_sha256'=>S5_SOURCE,'data_sha256'=>$plan['data_sha256'],'state'=>$state,'backup_directory'=>$backupDir,'registry_sha256'=>$registryHash];
    $review = hash('sha256',json_encode($reviewPlan,JSON_THROW_ON_ERROR));
    $summary = ['review'=>$review,'database'=>'u227071417_rp_drbike_next','table_counts'=>$counts,'core_tables'=>count($counts),
        'core_rows_after'=>array_sum(array_column($counts,'after')),'protected_tables'=>$plan['protected_tables'],'backup_directory'=>$backupDir,'database_updated'=>false,'original_accessed'=>false];
    $savedPlan = $directory.'/review-'.$review.'.json'; if (!is_file($savedPlan)) rmSave($savedPlan,$reviewPlan); else msAssert(json_decode(msRead($savedPlan),true,128,JSON_THROW_ON_ERROR) === $reviewPlan,'sql5_review_receipt_changed');
    if ($input['operation'] === 'preview-inplace') { while (ob_get_level()) ob_end_clean(); echo json_encode($summary,JSON_THROW_ON_ERROR).PHP_EOL; exit; }
    msAssert(is_string($input['review'] ?? null) && hash_equals($review,$input['review']),'sql5_reviewed_apply_required');
    msAssert(!file_exists($directory.'/apply-started.json') && !file_exists($directory.'/apply-complete.json'),'sql5_prior_attempt_requires_review');
    rmSave($directory.'/apply-started.json',$summary+['started_at'=>gmdate(DATE_ATOM)]);
    $foreignBefore = s5ForeignState($tenant);
    $tenant->exec("SET SESSION sql_mode='NO_AUTO_VALUE_ON_ZERO'"); $tenant->exec('SET FOREIGN_KEY_CHECKS=0'); $tenant->beginTransaction();
    foreach ($expectedTables as $table=>$spec) $tenant->exec('DELETE FROM `'.$table.'`');
    $statementCount = 0;
    foreach (s5Statements($archive) as $statement) { s5InsertTable($statement,$expectedTables); $tenant->exec($statement); $statementCount++; }
    msAssert($statementCount === $plan['insert_statements'],'sql5_insert_statement_count_changed');
    $verification = $incoming; $verification['tables'] = $expectedTables; fqVerify($tenant,$verification,true);
    $media = rmScanDelta($tenant,$namespace,$registry);
    msAssert($media['stats']['rejected'] === 0,'sql5_media_path_rejected');
    $knownMissingPath = MS_ROOT.'/shared/refresh-'.substr('b67bb5f05e2735ae047367099687720f9fb2f8f38f4ee815d2d4f34ffa4f51ab',0,24).'/media-delta-plan-fd9dbcb9ea2657d458c8f24ffd0c3b387e96930bd971dfdd8c2d831e0863dab3.json';
    $knownMissing = json_decode(msRead($knownMissingPath),true,128,JSON_THROW_ON_ERROR)['missing'];
    foreach ($media['missing'] as $field=>$paths) msAssert(array_diff_key($paths,$knownMissing[$field] ?? []) === [],'sql5_new_missing_media_requires_review');
    $copyBytes = array_sum(array_column($media['files'],'bytes')); msAssert($copyBytes <= 512*1024*1024 && disk_free_space($namespace) > $copyBytes+100*1024*1024,'sql5_incremental_media_budget_exceeded');
    foreach ($media['files'] as $relative=>$file) {
        msAssert(!str_contains($relative,'..') && !str_contains($relative,'\\') && !str_starts_with($relative,'/'),'sql5_media_destination_invalid');
        $destination = $namespace.'/'.$relative; $parent = $namespace;
        foreach (explode('/',dirname($relative)) as $part) { $parent .= '/'.$part; msAssert(!is_link($parent),'sql5_media_parent_linked'); if (!is_dir($parent)) msAssert(mkdir($parent,0700),'sql5_media_parent_failed'); msAssert(realpath($parent) === $parent,'sql5_media_parent_changed'); }
        msAssert(!file_exists($destination) && !is_link($destination),'sql5_media_collision');
        $temporary = $destination.'.incoming-'.bin2hex(random_bytes(8)); $sourceStream = fopen($file['source'],'rb'); $destinationStream = fopen($temporary,'x');
        msAssert(is_resource($sourceStream) && is_resource($destinationStream),'sql5_media_copy_unavailable'); chmod($temporary,0600);
        try { msAssert(stream_copy_to_stream($sourceStream,$destinationStream) === $file['bytes'],'sql5_media_copy_incomplete'); } finally { fclose($sourceStream); fclose($destinationStream); }
        msAssert(hash_file('sha256',$temporary) === $file['sha256'] && hash_file('sha256',$file['source']) === $file['sha256'] && !file_exists($destination) && rename($temporary,$destination),'sql5_media_copy_changed');
    }
    foreach ($media['updates'] as $update) {
        msAssert(in_array($update['table'].'.'.$update['column'],RM_PUBLIC,true) && isset($media['registry']['references'][$update['after']]),'sql5_public_media_update_denied');
        $query = $tenant->prepare('UPDATE `'.$update['table'].'` SET `'.$update['column'].'`=? WHERE id=? AND `'.$update['column'].'`=?');
        $query->execute([$update['after'],$update['id'],$update['before']]); msAssert($query->rowCount() === 1,'sql5_public_media_value_changed');
    }
    fqVerify($tenant,$verification,true);
    $foreignAfter = s5ForeignState($tenant); foreach ($foreignAfter as $key=>$orphans) msAssert($orphans <= ($foreignBefore[$key] ?? 0),'sql5_foreign_reference_regression');
    $registryBytes = json_encode($media['registry'],JSON_THROW_ON_ERROR); msAssert(strlen($registryBytes) <= 4*1024*1024,'sql5_media_registry_too_large');
    $temporary = $namespace.'/sql5-registry-'.bin2hex(random_bytes(8)).'.json'; rmSave($temporary,$media['registry']);
    msAssert(hash_file('sha256',$registryPath) === $registryHash && rename($temporary,$registryPath),'sql5_media_registry_promotion_failed');
    $tenant->commit(); $committed = true; $tenant->exec('SET FOREIGN_KEY_CHECKS=1');
    $summary['database_updated'] = true; $summary['media_files_added'] = count($media['files']); $summary['media_bytes_added'] = $copyBytes;
    $summary['catalog_urls_rewritten'] = count($media['updates']); $summary['known_missing_media'] = array_sum(array_map('count',$media['missing'])); $summary['completed_at'] = gmdate(DATE_ATOM);
    rmSave($directory.'/apply-complete.json',$summary); while (ob_get_level()) ob_end_clean(); echo json_encode($summary,JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    if ($tenant instanceof PDO && $tenant->inTransaction()) $tenant->rollBack();
    while (ob_get_level()) ob_end_clean();
    echo json_encode(['error'=>preg_match('/^[a-z][a-z0-9_]{0,89}$/D',$error->getMessage()) ? $error->getMessage() : 'sql5_inplace_failed',
        'type'=>get_class($error),'exception_file'=>basename($error->getFile()),'exception_line'=>$error->getLine(),
        'verification_table'=>$GLOBALS['fqVerificationTable'] ?? null,'database_updated'=>$committed],JSON_THROW_ON_ERROR).PHP_EOL; exit(3);
}
