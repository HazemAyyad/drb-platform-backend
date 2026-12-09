<?php
declare(strict_types=1);
const S6_SOURCE = 'a5eb4e6eb87062f162660da01ef3e0a3b07c3df25248823ab76e27d6736a3bdf';
const S6_PROTECTED = '/^(?:security_access_visitors$|online_store_|social_|notification_|admin_notification|admin_device_tokens$|employee_notification|support_|app_settings$|users$|personal_access_tokens$|sessions$|jobs$|failed_jobs$|migrations$|password_reset)/D';
function s6Statements(string $archive): Generator {
    $stream = gzopen($archive,'rb'); if (!is_resource($stream)) throw new RuntimeException('sql6_payload_unavailable');
    $quote = null; $escaped = false; $statement = '';
    try {
        while (!gzeof($stream)) {
            $chunk = gzread($stream,65536); if (!is_string($chunk)) throw new RuntimeException('sql6_payload_read_failed');
            for ($i=0,$length=strlen($chunk);$i<$length;$i++) {
                $char = $chunk[$i]; $statement .= $char;
                if ($quote !== null) {
                    if ($escaped) $escaped = false;
                    elseif ($char === '\\' && $quote !== '`') $escaped = true;
                    elseif ($char === $quote) $quote = null;
                } elseif (in_array($char,["'",'"','`'],true)) $quote = $char;
                elseif ($char === ';') { yield trim($statement); $statement = ''; }
                if (strlen($statement) > 16*1024*1024) throw new RuntimeException('sql6_statement_too_large');
            }
        }
        if ($quote !== null || trim($statement) !== '') throw new RuntimeException('sql6_payload_incomplete');
    } finally { gzclose($stream); }
}
function s6InsertTable(string $statement,array $tables): string {
    if (!preg_match('/^INSERT INTO `([a-z][a-z0-9_]*)` \( (.+?) \) VALUES \(/sD',$statement,$match)) throw new RuntimeException('sql6_insert_only_required');
    $table = $match[1];
    if (!isset($tables[$table]) || preg_match(S6_PROTECTED,$table)) throw new RuntimeException('sql6_protected_table_denied');
    $rename = ['maintenance'=>['reciept_time'=>'receipt_time'],'pictures'=>['img'=>'file']][$table] ?? [];
    $columns = array_map(fn($column)=>'`'.($rename[$column] ?? $column).'`',$tables[$table]['columns']);
    if ($match[2] !== implode(' , ',$columns)) throw new RuntimeException('sql6_insert_columns_changed');
    return $table;
}
function s6ForeignState(PDO $db): array {
    $rows = $db->query('SELECT CONSTRAINT_NAME,TABLE_NAME,COLUMN_NAME,REFERENCED_TABLE_NAME,REFERENCED_COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY TABLE_NAME,CONSTRAINT_NAME,ORDINAL_POSITION')->fetchAll(PDO::FETCH_ASSOC);
    $groups = [];
    foreach ($rows as $row) { foreach ($row as $name) msAssert(preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D',$name) === 1,'sql6_foreign_identifier_invalid'); $groups[$row['TABLE_NAME'].':'.$row['CONSTRAINT_NAME']][] = $row; }
    $state = [];
    foreach ($groups as $key=>$columns) {
        $join = []; $nonnull = [];
        foreach ($columns as $column) { $join[] = 'c.`'.$column['COLUMN_NAME'].'`=p.`'.$column['REFERENCED_COLUMN_NAME'].'`'; $nonnull[] = 'c.`'.$column['COLUMN_NAME'].'` IS NOT NULL'; }
        $first = $columns[0];
        $state[$key] = (int)$db->query('SELECT COUNT(*) FROM `'.$first['TABLE_NAME'].'` c LEFT JOIN `'.$first['REFERENCED_TABLE_NAME'].'` p ON '.implode(' AND ',$join).' WHERE '.implode(' AND ',$nonnull).' AND p.`'.$first['REFERENCED_COLUMN_NAME'].'` IS NULL')->fetchColumn();
    }
    return $state;
}
if (defined('S6_LIBRARY_ONLY')) return;
$committed = false; $tenant = null;
try {
    $input = $envelope['payload'] ?? [];
    if (!in_array($input['operation'] ?? '',['preview-inplace','apply-inplace','verify-inplace'],true) || ($input['source_frozen'] ?? false) !== true) throw new RuntimeException('explicit_sql6_frozen_refresh_required');
    if ($input['operation']==='apply-inplace' && ($input['platform_unmodified'] ?? false)!==true) throw new RuntimeException('sql6_platform_unmodified_confirmation_required');
    define('SQL6_CURRENT_LIBRARY_ONLY',true); eval(base64_decode($envelope['current_library'],true));
    extract(msOpenSql6Current($input),EXTR_OVERWRITE);
    define('D6_LIBRARY_ONLY',true); eval(base64_decode($envelope['delta_library'],true));
    eval(base64_decode($envelope['user_library'],true));
    function rpAssert(bool $ok,string $code): void { msAssert($ok,$code); }
    define('RP_SOURCE',S6_SOURCE); define('RP_STORE',MS_STORE);
    define('RM_LIBRARY_ONLY',true); eval(base64_decode($envelope['media_library'],true));
    define('FQ_LIBRARY_ONLY',true); eval(base64_decode($envelope['quarantine_library'],true));
    $plan = $input['data_plan']; $incoming = $input['incoming_manifest'];
    msAssert(($plan['purpose'] ?? '') === 'sql6_same_database_core_data' && ($plan['database'] ?? '') === 'u227071417_rp_drbike_next'
        && ($plan['source_sha256'] ?? '') === S6_SOURCE && ($incoming['source_sha256'] ?? '') === S6_SOURCE,'sql6_data_plan_changed');
    $expectedTables = array_filter($incoming['tables'],fn($name)=>!preg_match(S6_PROTECTED,$name),ARRAY_FILTER_USE_KEY);
    msAssert($plan['tables'] === $expectedTables && count($expectedTables) === 242,'sql6_core_table_set_changed');
    $directory = MS_ROOT.'/shared/sql6-inplace-v2-'.substr(S6_SOURCE,0,24);
    msAssert(realpath($directory) === $directory && !is_link($directory),'sql6_inplace_directory_changed');
    $archive = $directory.'/core-data-safe.sql.gz';
    msAssert(!is_link($archive) && is_file($archive) && filesize($archive) === $plan['gzip_bytes'] && hash_file('sha256',$archive) === $plan['gzip_sha256'],'sql6_data_archive_changed');
    $stream = gzopen($archive,'rb'); $hash = hash_init('sha256'); $bytes = 0;
    while (!gzeof($stream)) { $chunk = gzread($stream,1048576); msAssert(is_string($chunk),'sql6_data_read_failed'); $bytes += strlen($chunk); msAssert($bytes <= $plan['data_bytes'],'sql6_data_length_changed'); hash_update($hash,$chunk); }
    gzclose($stream); msAssert($bytes === $plan['data_bytes'] && hash_final($hash) === $plan['data_sha256'],'sql6_data_hash_changed');
    $backupDir = $input['backup_directory'] ?? '';
    msAssert(preg_match('~^'.preg_quote(MS_ROOT,'~').'/shared/sql6-current-backup-[a-f0-9]{24}$~D',$backupDir) === 1 && realpath($backupDir) === $backupDir,'sql6_backup_scope_changed');
    $backup = json_decode(msRead($backupDir.'/backup-receipt.json'),true,128,JSON_THROW_ON_ERROR);
    msAssert(($backup['purpose'] ?? '') === 'same_database_sql6_refresh_backup' && ($backup['database'] ?? '') === 'u227071417_rp_drbike_next'
        && ($backup['source_sha256'] ?? '') === S6_SOURCE && !is_link($backupDir.'/database.sql.gz') && hash_file('sha256',$backupDir.'/database.sql.gz') === $backup['gzip_sha256'],'sql6_verified_backup_required');
    if ($input['operation']==='verify-inplace') {
        $complete=json_decode(msRead($directory.'/apply-complete.json'),true,128,JSON_THROW_ON_ERROR);
        msAssert(($complete['database_updated'] ?? false)===true,'sql6_completed_apply_required');
        $tenant->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        $verification=$incoming; $verification['tables']=$expectedTables+['users'=>$incoming['tables']['users']];
        $verified=fqVerify($tenant,$verification,true);
        foreach ([124,125] as $id) {
            $query=$tenant->prepare('SELECT email,password,type,is_blocked,deleted_at FROM users WHERE id=?'); $query->execute([$id]); $local=$query->fetch(PDO::FETCH_ASSOC);
            $members=$db->table('store_memberships as m')->join('platform_users as u','u.id','=','m.platform_user_id')->where('m.store_id',MS_STORE)->where('m.tenant_user_id',$id)->select('m.role','m.status','u.email','u.password','u.is_super_admin')->get();
            msAssert(count($members)===1 && $members[0]->role==='employee' && $members[0]->status==='active' && !$members[0]->is_super_admin
                && $members[0]->email===strtolower(trim($local['email'])) && hash_equals($members[0]->password,$local['password']) && $local['deleted_at']===null && !$local['is_blocked'],'sql6_employee_identity_verification_failed');
        }
        $namespace=realpath($release.'/storage/app/tenant-files/tenants/'.MS_STORE);
        msAssert(in_array($namespace,[MS_ROOT.'/shared/storage/app/tenant-files/tenants/'.MS_STORE,$release.'/storage/app/tenant-files/tenants/'.MS_STORE],true),'sql6_verify_namespace_changed');
        $registry=json_decode(msRead($namespace.'/imported-media.json'),true,128,JSON_THROW_ON_ERROR);
        $media=rmScanDelta($tenant,$namespace,$registry);
        msAssert(count($media['files'])===0 && count($media['updates'])===0 && $media['stats']['rejected']===0,'sql6_media_reconciliation_incomplete');
        msAssert(array_sum(array_map('count',$media['missing']))===5,'sql6_missing_media_changed');
        $tenant->exec('ROLLBACK');
        while(ob_get_level()) ob_end_clean();
        echo json_encode($verified+['verified_source_tables'=>count($verification['tables']),'database'=>'u227071417_rp_drbike_next','employee_identities_verified'=>2,'media_reconciled'=>true,'known_missing_media'=>5,'database_writes'=>false,'original_database_accessed'=>false],JSON_THROW_ON_ERROR).PHP_EOL; exit;
    }
    $lockPath = MS_ROOT.'/shared/retail-runtime-push.lock'; msAssert(!is_link($lockPath),'sql6_refresh_lock_linked');
    $runtimeLock = fopen($lockPath,'c'); msAssert($runtimeLock !== false && flock($runtimeLock,LOCK_EX|LOCK_NB),'sql6_refresh_runtime_busy');
    msAssert((int)$db->selectOne('SELECT GET_LOCK(?,5) AS acquired',['retail-store:'.MS_STORE])->acquired === 1,'sql6_refresh_store_busy');
    $state = []; $counts = [];
    $userState=['rows'=>(int)$tenant->query('SELECT COUNT(*) FROM users')->fetchColumn(),
        'schema_sha256'=>hash('sha256',$tenant->query('SHOW CREATE TABLE users')->fetch(PDO::FETCH_NUM)[1]),
        'checksum'=>(string)$tenant->query('CHECKSUM TABLE users EXTENDED')->fetch(PDO::FETCH_NUM)[1]];
    msAssert($userState===($backup['tables']['users'] ?? null),'sql6_users_changed_since_backup');
    $userPlan=u6Plan($tenant,$db,$input['user_operations']);
    msAssert((int)$tenant->query('SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()')->fetchColumn() === 0,'sql6_trigger_review_required');
    foreach ($tenant->query('SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchAll(PDO::FETCH_ASSOC) as $engine) {
        if (isset($expectedTables[$engine['TABLE_NAME']])) msAssert(strtoupper((string)$engine['ENGINE']) === 'INNODB','sql6_transactional_tables_required');
    }
    foreach ($expectedTables as $table=>$spec) {
        $GLOBALS['fqVerificationTable']=$table;
        msAssert(preg_match('/^[a-z][a-z0-9_]*$/D',$table) === 1,'sql6_table_name_invalid');
        $current = ['rows'=>(int)$tenant->query('SELECT COUNT(*) FROM `'.$table.'`')->fetchColumn(),
            'schema_sha256'=>hash('sha256',$tenant->query('SHOW CREATE TABLE `'.$table.'`')->fetch(PDO::FETCH_NUM)[1]),
            'checksum'=>(string)$tenant->query('CHECKSUM TABLE `'.$table.'` EXTENDED')->fetch(PDO::FETCH_NUM)[1]];
        msAssert($current === ($backup['tables'][$table] ?? null),'sql6_current_changed_since_backup');
        $state[$table] = $current; $counts[$table] = ['before'=>$current['rows'],'after'=>$spec['rows']];
    }
    $namespace = realpath($release.'/storage/app/tenant-files/tenants/'.MS_STORE);
    msAssert(in_array($namespace,[MS_ROOT.'/shared/storage/app/tenant-files/tenants/'.MS_STORE,$release.'/storage/app/tenant-files/tenants/'.MS_STORE],true),'sql6_media_namespace_changed');
    $registryPath = $namespace.'/imported-media.json'; $registry = json_decode(msRead($registryPath),true,128,JSON_THROW_ON_ERROR); $registryHash = hash_file('sha256',$registryPath);
    $reviewPlan = ['source_sha256'=>S6_SOURCE,'data_sha256'=>$plan['data_sha256'],'state'=>$state,'backup_directory'=>$backupDir,'registry_sha256'=>$registryHash,'user_plan'=>$userPlan];
    $review = hash('sha256',json_encode($reviewPlan,JSON_THROW_ON_ERROR));
    $summary = ['review'=>$review,'database'=>'u227071417_rp_drbike_next','table_counts'=>$counts,'core_tables'=>count($counts),
        'core_rows_after'=>array_sum(array_column($counts,'after')),'protected_tables'=>$plan['protected_tables'],'backup_directory'=>$backupDir,'database_updated'=>false,'original_accessed'=>false];
    $savedPlan = $directory.'/review-'.$review.'.json'; if (!is_file($savedPlan)) rmSave($savedPlan,$reviewPlan); else msAssert(json_decode(msRead($savedPlan),true,128,JSON_THROW_ON_ERROR) === $reviewPlan,'sql6_review_receipt_changed');
    if ($input['operation'] === 'preview-inplace') { while (ob_get_level()) ob_end_clean(); echo json_encode($summary,JSON_THROW_ON_ERROR).PHP_EOL; exit; }
    msAssert(is_string($input['review'] ?? null) && hash_equals($review,$input['review']),'sql6_reviewed_apply_required');
    msAssert(!file_exists($directory.'/apply-started.json') && !file_exists($directory.'/apply-complete.json'),'sql6_prior_attempt_requires_review');
    rmSave($directory.'/apply-started.json',$summary+['started_at'=>gmdate(DATE_ATOM)]);
    $foreignBefore = s6ForeignState($tenant);
    $tenant->exec("SET SESSION sql_mode='NO_AUTO_VALUE_ON_ZERO'"); $tenant->exec('SET FOREIGN_KEY_CHECKS=0'); $tenant->beginTransaction();
    u6ApplyLocal($tenant,$userPlan);
    foreach ($expectedTables as $table=>$spec) $tenant->exec('DELETE FROM `'.$table.'`');
    $statementCount = 0;
    foreach (s6Statements($archive) as $statement) { s6InsertTable($statement,$expectedTables); $tenant->exec($statement); $statementCount++; }
    msAssert($statementCount === $plan['insert_statements'],'sql6_insert_statement_count_changed');
    $verification = $incoming; $verification['tables'] = $expectedTables; fqVerify($tenant,$verification,true);
    $media = rmScanDelta($tenant,$namespace,$registry);
    msAssert($media['stats']['rejected'] === 0,'sql6_media_path_rejected');
    $knownMissingPath = MS_ROOT.'/shared/refresh-'.substr('b67bb5f05e2735ae047367099687720f9fb2f8f38f4ee815d2d4f34ffa4f51ab',0,24).'/media-delta-plan-fd9dbcb9ea2657d458c8f24ffd0c3b387e96930bd971dfdd8c2d831e0863dab3.json';
    $knownMissing = json_decode(msRead($knownMissingPath),true,128,JSON_THROW_ON_ERROR)['missing'];
    foreach ($media['missing'] as $field=>$paths) msAssert(array_diff_key($paths,$knownMissing[$field] ?? []) === [],'sql6_new_missing_media_requires_review');
    $copyBytes = array_sum(array_column($media['files'],'bytes')); msAssert($copyBytes <= 512*1024*1024 && disk_free_space($namespace) > $copyBytes+100*1024*1024,'sql6_incremental_media_budget_exceeded');
    foreach ($media['files'] as $relative=>$file) {
        msAssert(!str_contains($relative,'..') && !str_contains($relative,'\\') && !str_starts_with($relative,'/'),'sql6_media_destination_invalid');
        $destination = $namespace.'/'.$relative; $parent = $namespace;
        foreach (explode('/',dirname($relative)) as $part) { $parent .= '/'.$part; msAssert(!is_link($parent),'sql6_media_parent_linked'); if (!is_dir($parent)) msAssert(mkdir($parent,0700),'sql6_media_parent_failed'); msAssert(realpath($parent) === $parent,'sql6_media_parent_changed'); }
        msAssert(!file_exists($destination) && !is_link($destination),'sql6_media_collision');
        $temporary = $destination.'.incoming-'.bin2hex(random_bytes(8)); $sourceStream = fopen($file['source'],'rb'); $destinationStream = fopen($temporary,'x');
        msAssert(is_resource($sourceStream) && is_resource($destinationStream),'sql6_media_copy_unavailable'); chmod($temporary,0600);
        try { msAssert(stream_copy_to_stream($sourceStream,$destinationStream) === $file['bytes'],'sql6_media_copy_incomplete'); } finally { fclose($sourceStream); fclose($destinationStream); }
        msAssert(hash_file('sha256',$temporary) === $file['sha256'] && hash_file('sha256',$file['source']) === $file['sha256'] && !file_exists($destination) && rename($temporary,$destination),'sql6_media_copy_changed');
    }
    foreach ($media['updates'] as $update) {
        msAssert(in_array($update['table'].'.'.$update['column'],RM_PUBLIC,true) && isset($media['registry']['references'][$update['after']]),'sql6_public_media_update_denied');
        $query = $tenant->prepare('UPDATE `'.$update['table'].'` SET `'.$update['column'].'`=? WHERE id=? AND `'.$update['column'].'`=?');
        $query->execute([$update['after'],$update['id'],$update['before']]); msAssert($query->rowCount() === 1,'sql6_public_media_value_changed');
    }
    fqVerify($tenant,$verification,true);
    $foreignAfter = s6ForeignState($tenant); foreach ($foreignAfter as $key=>$orphans) msAssert($orphans <= ($foreignBefore[$key] ?? 0),'sql6_foreign_reference_regression');
    $registryBytes = json_encode($media['registry'],JSON_THROW_ON_ERROR); msAssert(strlen($registryBytes) <= 4*1024*1024,'sql6_media_registry_too_large');
    $temporary = $namespace.'/sql6-registry-'.bin2hex(random_bytes(8)).'.json'; rmSave($temporary,$media['registry']);
    msAssert(hash_file('sha256',$registryPath) === $registryHash && rename($temporary,$registryPath),'sql6_media_registry_promotion_failed');
    $tenant->commit(); $committed = true; $tenant->exec('SET FOREIGN_KEY_CHECKS=1');
    $summary += u6ApplyIdentity($db,$store,$userPlan);
    $summary['database_updated'] = true; $summary['media_files_added'] = count($media['files']); $summary['media_bytes_added'] = $copyBytes;
    $summary['catalog_urls_rewritten'] = count($media['updates']); $summary['known_missing_media'] = array_sum(array_map('count',$media['missing'])); $summary['completed_at'] = gmdate(DATE_ATOM);
    rmSave($directory.'/apply-complete.json',$summary); while (ob_get_level()) ob_end_clean(); echo json_encode($summary,JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    if ($tenant instanceof PDO && $tenant->inTransaction()) $tenant->rollBack();
    while (ob_get_level()) ob_end_clean();
    echo json_encode(['error'=>preg_match('/^[a-z][a-z0-9_]{0,89}$/D',$error->getMessage()) ? $error->getMessage() : 'sql6_inplace_failed',
        'type'=>get_class($error),'exception_file'=>basename($error->getFile()),'exception_line'=>$error->getLine(),
        'sql_state'=>$error instanceof PDOException ? ($error->errorInfo[0] ?? null) : null,
        'driver_code'=>$error instanceof PDOException ? ($error->errorInfo[1] ?? null) : null,
        'verification_table'=>$GLOBALS['fqVerificationTable'] ?? null,'database_updated'=>$committed],JSON_THROW_ON_ERROR).PHP_EOL; exit(3);
}
