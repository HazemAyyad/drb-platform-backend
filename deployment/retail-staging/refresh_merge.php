<?php
declare(strict_types=1);

const RF_SOCIAL = ['social_contacts','social_conversations','social_messages','social_message_reports','social_message_user_states'];
const RF_UNION = ['online_store_engagement_receipts','online_store_popup_events'];
const RF_STALE = ['personal_access_tokens','online_store_customer_sessions','online_store_customer_recovery_outbox','online_store_customer_recovery','jobs','failed_jobs','sessions','admin_device_tokens','notification_device_sounds'];
const RF_OUTBOX = ['employee_operation_requests','employee_push_outbox','employee_identity_outbox','platform_mail_outbox'];
function rfRows(PDO $db, string $table): array {
    rpAssert(preg_match('/^[a-z_]+$/D',$table) === 1,'merge_table_invalid');
    return $db->query('SELECT * FROM `'.$table.'` ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
}
function rfNatural(string $table, array $row): string {
    $columns = match ($table) {
        'social_contacts' => ['channel','external_id'],
        'social_conversations' => !empty($row['external_thread_id']) ? ['channel','external_thread_id'] : ['id','social_contact_id','channel'],
        'social_messages' => !empty($row['meta_message_id']) ? ['channel','meta_message_id'] : (!empty($row['client_message_id']) ? ['social_conversation_id','client_message_id'] : ['id','social_conversation_id','social_contact_id','channel']),
        default => ['id'],
    };
    return json_encode(array_map(fn($column)=>$row[$column] ?? null,$columns),JSON_THROW_ON_ERROR);
}
function rfUnion(string $table, array $old, array $incoming): array {
    $rows = []; $keys = []; $operations = [];
    foreach ($incoming as $row) { $rows[(string)$row['id']] = $row; $key = rfNatural($table,$row); $keys[$key] = (string)$row['id']; }
    foreach ($old as $row) {
        $id = (string)$row['id']; $key = rfNatural($table,$row);
        rpAssert(!isset($keys[$key]) || $keys[$key] === $id,'merge_natural_key_collision');
        if (isset($rows[$id])) {
            rpAssert(rfNatural($table,$rows[$id]) === $key,'merge_row_identity_collision');
            if ($rows[$id] === $row) continue;
            if (in_array($table,RF_UNION,true) || $table === 'social_messages') throw new RuntimeException('merge_existing_content_conflict');
            // Keep the most recently edited provider metadata; never remap IDs.
            if (($rows[$id]['updated_at'] ?? '') > ($row['updated_at'] ?? '')) continue;
        }
        $operations[] = ['table'=>$table,'before'=>$rows[$id] ?? null,'after'=>$row];
        $rows[$id] = $row; $keys[$key] = $id;
    }
    return $operations;
}
function rfWrite(PDO $db, array $operation): void {
    $table = $operation['table']; $after = $operation['after']; $before = $operation['before'];
    rpAssert(in_array($table,array_merge(RF_SOCIAL,RF_UNION,['app_settings']),true),'merge_write_table_denied');
    $columns = array_keys($after); foreach ($columns as $column) rpAssert(preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D',$column) === 1,'merge_column_invalid');
    $current = rpSelect($db,'SELECT * FROM `'.$table.'` WHERE id=? FOR UPDATE',[$after['id']]);
    rpAssert(($current[0] ?? null) === $before,'merge_target_row_changed');
    if ($before === null) {
        $query = $db->prepare('INSERT INTO `'.$table.'` (`'.implode('`,`',$columns).'`) VALUES ('.implode(',',array_fill(0,count($columns),'?')).')'); $query->execute(array_values($after));
    } else {
        $values = array_values($after); $values[] = $after['id'];
        $query = $db->prepare('UPDATE `'.$table.'` SET '.implode(',',array_map(fn($column)=>'`'.$column.'`=?',$columns)).' WHERE id=?'); $query->execute($values);
    }
    rpAssert(rpSelect($db,'SELECT * FROM `'.$table.'` WHERE id=?',[$after['id']])[0] === $after,'merge_write_verification_failed');
}
function rfVerifyPrevious(PDO $old, array $previous): void {
    rpAssert(($previous['source_sha256'] ?? '') === '2b0efafe9de55384a7fbf0d1e01160b9ad77a406fe285197f973297b27aa48b3','merge_previous_snapshot_required');
    // Stop rather than overwrite financial/inventory work performed in the old
    // platform copy after its import. Counts/sums are a gate, not row equality.
    foreach ($previous['tables'] as $table => $spec) {
        rpAssert(preg_match('/^[a-z][a-z0-9_]*$/D',$table) === 1,'merge_baseline_table_invalid');
        if ($table === 'security_access_visitors' || preg_match('/^(?:online_store_|social_|notification_|admin_notification|admin_device_tokens$|employee_notification|support_|app_settings$|personal_access_tokens$|sessions$|jobs$|failed_jobs$|migrations$|password_reset)/D',$table)) continue;
        rpAssert((int)$old->query('SELECT COUNT(*) FROM `'.$table.'`')->fetchColumn() === $spec['rows'],'merge_current_business_count_changed');
        $parts = [];
        foreach ($spec['numeric_sums'] ?? [] as $column => $sum) {
            rpAssert(preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D',$column) === 1 && is_string($sum) && preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/D',$sum) === 1,'merge_baseline_numeric_invalid');
            $parts[] = '(COALESCE(SUM(`'.$column.'`),0)=CAST('.$old->quote($sum).' AS DECIMAL(65,20)))';
        }
        if ($parts) foreach ($old->query('SELECT '.implode(',',$parts).' FROM `'.$table.'`')->fetch(PDO::FETCH_NUM) as $same) rpAssert((int)$same === 1,'merge_current_business_totals_changed');
    }
}
if (defined('RF_LIBRARY_ONLY')) return;
try {
    umask(0077); ini_set('display_errors','0'); ini_set('log_errors','0');
    $input = $envelope['payload'] ?? [];
    if (!in_array($input['merge_action'] ?? '',['preview','apply','recovery-plan','recovery-archive'],true)) throw new RuntimeException('explicit_merge_action_required');
    define('RP_LIBRARY_ONLY',true); eval(base64_decode($envelope['review_library'],true));
    define('RM_LIBRARY_ONLY',true); eval(base64_decode($envelope['media_library'],true));
    define('FQ_LIBRARY_ONLY',true); eval(base64_decode($envelope['quarantine_library'],true));
    extract(rpOpenReview($input),EXTR_SKIP);
    rpAssert(($input['snapshot']['source_sha256'] ?? '') === RP_SOURCE,'merge_source_manifest_changed');
    rpAssert(is_string($input['media_review'] ?? null) && preg_match('/^[a-f0-9]{64}$/D',$input['media_review']) === 1,'reviewed_merge_media_required');
    $media = rpJson($directory.'/media-delta-plan-'.$input['media_review'].'.json');
    rpAssert(hash('sha256',json_encode($media,JSON_THROW_ON_ERROR)) === $input['media_review'] && ($media['source_sha256'] ?? '') === RP_SOURCE,'merge_media_plan_changed');
    $done = rpJson($directory.'/media-delta-complete-'.$input['media_review'].'.json');
    rpAssert(($done['review'] ?? '') === $input['media_review'],'merge_media_copy_required');
    if (str_starts_with($input['merge_action'],'recovery-')) {
        rpAssert(!is_file($directory.'/merge-complete.json'),'completed_merge_cannot_be_recovered');
        $started = rpJson($directory.'/merge-started.json'); $saved = rpJson($directory.'/merge-before.json');
        if ($input['merge_action'] === 'recovery-archive') {
            $lockPath = RP_ROOT.'/shared/retail-runtime-push.lock'; rpAssert(!is_link($lockPath),'merge_runtime_lock_linked');
            $runtimeLock = fopen($lockPath,'c'); rpAssert($runtimeLock !== false && flock($runtimeLock,LOCK_EX|LOCK_NB),'merge_runtime_busy');
            rpAssert((int)rpSelect($central,'SELECT GET_LOCK(?,5) AS acquired',['retail-store:'.RP_STORE])[0]['acquired'] === 1,'merge_store_busy');
        }
        fqVerify($next,$input['snapshot'],true);
        foreach ($saved['tables'] as $table => $rows) rpAssert(rfRows($next,$table) === $rows,'failed_merge_target_not_restored');
        rpAssert(hash_file('sha256',$media['namespace'].'/imported-media.json') === $media['registry_before_sha256'],'failed_merge_registry_not_restored');
        foreach ($media['files'] as $relative => $file) {
            $staged = $directory.'/media-delta-files/'.$relative;
            rpAssert(!is_link($staged) && is_file($staged) && hash_file('sha256',$staged) === $file['sha256'],'failed_merge_staged_file_changed');
        }
        $recoveryReview = hash('sha256',json_encode([$started,$saved,$input['media_review']],JSON_THROW_ON_ERROR));
        if ($input['merge_action'] === 'recovery-archive') {
            rpAssert(is_string($input['review'] ?? null) && hash_equals($recoveryReview,$input['review']),'reviewed_merge_recovery_changed');
            $archive = $directory.'/failed-merge-'.$recoveryReview.'-'.bin2hex(random_bytes(8)); rpAssert(mkdir($archive,0700),'merge_recovery_archive_failed');
            foreach (['merge-started.json','merge-before.json'] as $name) rpAssert(rename($directory.'/'.$name,$archive.'/'.$name),'merge_recovery_archive_failed');
        }
        foreach ([$old,$next,$central] as $db) $db->exec('ROLLBACK');
        echo json_encode(['review'=>$recoveryReview,'rollback_verified'=>true,'attempt_archived'=>$input['merge_action'] === 'recovery-archive','database_writes'=>false,'application_binding_changed'=>false],JSON_THROW_ON_ERROR).PHP_EOL; exit;
    }
    rpAssert(!is_file($directory.'/merge-complete.json') && !is_file($directory.'/merge-started.json'),'prior_merge_requires_review');
    $runtimeLock = null;
    if ($input['merge_action'] === 'apply') {
        $lockPath = RP_ROOT.'/shared/retail-runtime-push.lock'; rpAssert(!is_link($lockPath),'merge_runtime_lock_linked');
        $runtimeLock = fopen($lockPath,'c'); rpAssert($runtimeLock !== false && flock($runtimeLock,LOCK_EX|LOCK_NB),'merge_runtime_busy');
        rpAssert((int)rpSelect($central,'SELECT GET_LOCK(?,5) AS acquired',['retail-store:'.RP_STORE])[0]['acquired'] === 1,'merge_store_busy');
        // Reopen consistent snapshots after acquiring both producer locks.
        foreach ([$old,$next,$central] as $db) { $db->exec('ROLLBACK'); $db->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY'); }
    }
    fqVerify($next,$input['snapshot'],true);
    rfVerifyPrevious($old,$input['previous_snapshot'] ?? []);
    $operations = []; $basis = [];
    foreach (array_merge(RF_SOCIAL,RF_UNION) as $table) {
        $before = rfRows($old,$table); $incoming = rfRows($next,$table);
        $basis[$table] = hash('sha256',json_encode([$before,$incoming],JSON_THROW_ON_ERROR));
        $operations = array_merge($operations,rfUnion($table,$before,$incoming));
    }
    $oldSettings = rfRows($old,'app_settings'); $incomingSettings = rfRows($next,'app_settings');
    $basis['app_settings'] = hash('sha256',json_encode([$oldSettings,$incomingSettings],JSON_THROW_ON_ERROR));
    $byKey = []; foreach ($incomingSettings as $row) $byKey[$row['key']] = $row;
    foreach ($oldSettings as $row) {
        if (!str_starts_with($row['key'],'platform_meta_poll_') && !str_starts_with($row['key'],'app_update_')) continue;
        $before = $byKey[$row['key']] ?? null; if ($before !== null) $row['id'] = $before['id'];
        if ($row !== $before) $operations[] = ['table'=>'app_settings','before'=>$before,'after'=>$row];
    }
    // No ERP entities created in the platform may disappear silently.
    foreach (['users','customers','products'] as $table) {
        $comparison = rpCompare($old,$next,$table);
        rpAssert(($comparison['current_only_rows'] ?? 1) === 0,'merge_current_erp_rows_require_review'); $basis[$table] = $comparison['review_fingerprint'];
    }
    $members = rpSelect($central,"SELECT tenant_user_id,role FROM store_memberships WHERE store_id=? AND status='active' ORDER BY tenant_user_id",[RP_STORE]);
    foreach ($members as $member) {
        $before = rpSelect($old,'SELECT email,password,type,is_blocked,deleted_at FROM users WHERE id=?',[$member['tenant_user_id']]);
        $after = rpSelect($next,'SELECT email,password,type,is_blocked,deleted_at FROM users WHERE id=?',[$member['tenant_user_id']]);
        rpAssert(count($before) === 1 && count($after) === 1 && $before[0]['email'] === $after[0]['email'] && hash_equals($before[0]['password'],$after[0]['password'])
            && $before[0]['type'] === $after[0]['type'] && !$after[0]['is_blocked'] && $after[0]['deleted_at'] === null,'merge_member_identity_requires_review');
    }
    foreach (RF_OUTBOX as $table) rpAssert((int)$old->query('SELECT COUNT(*) FROM `'.$table.'`')->fetchColumn() === 0 && (int)$next->query('SELECT COUNT(*) FROM `'.$table.'`')->fetchColumn() === 0,'merge_pending_operation_requires_review');
    $stale = [];
    $present = array_column($next->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM),0);
    $staleTables = array_values(array_intersect(RF_STALE,$present));
    foreach ($staleTables as $table) $stale[$table] = (int)$next->query('SELECT COUNT(*) FROM `'.$table.'`')->fetchColumn();
    $deviceForeign = rpSelect($next,"SELECT DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=? AND TABLE_NAME='notification_delivery_attempts' AND CONSTRAINT_NAME='notification_delivery_attempts_admin_device_token_id_foreign'",[RP_NEXT]);
    rpAssert($deviceForeign === [['DELETE_RULE'=>'SET NULL']],'merge_notification_device_rule_changed');
    $deviceReferences = (int)$next->query('SELECT COUNT(*) FROM notification_delivery_attempts WHERE admin_device_token_id IS NOT NULL')->fetchColumn();
    $namespace = $media['namespace'];
    rpAssert(is_string($namespace) && realpath($namespace) === $namespace && in_array($namespace,[$release.'/storage/app/tenant-files/tenants/'.RP_STORE,RP_ROOT.'/shared/storage/app/tenant-files/tenants/'.RP_STORE],true),'merge_media_namespace_changed');
    rpAssert(hash_file('sha256',$namespace.'/imported-media.json') === $media['registry_before_sha256'],'merge_registry_changed');
    $plan = ['source_sha256'=>RP_SOURCE,'media_review'=>$input['media_review'],'basis'=>$basis,'members'=>$members,'operations'=>$operations,'stale_rows_to_revoke'=>$stale,'historical_device_references_to_detach'=>$deviceReferences];
    $review = hash('sha256',json_encode($plan,JSON_THROW_ON_ERROR));
    $counts = []; foreach ($operations as $operation) $counts[$operation['table']] = ($counts[$operation['table']] ?? 0)+1;
    $summary = ['review'=>$review,'operations_by_table'=>$counts,'stale_rows_to_revoke'=>$stale,'media_files'=>count($media['files']),'catalog_url_updates'=>count($media['updates']),
        'historical_device_references_to_detach'=>$deviceReferences,'original_accessed'=>false,'application_binding_changed'=>false,'current_database_changed'=>false,'merged'=>false];
    $planPath = $directory.'/merge-plan-'.$review.'.json'; if (!is_file($planPath)) rmSave($planPath,$plan); else rpAssert(rpJson($planPath) === $plan,'merge_plan_changed');
    if ($input['merge_action'] === 'preview') { foreach ([$old,$next,$central] as $db) $db->exec('ROLLBACK'); echo json_encode($summary,JSON_THROW_ON_ERROR).PHP_EOL; exit; }
    rpAssert(is_string($input['review'] ?? null) && hash_equals($review,$input['review']),'reviewed_merge_plan_changed');
    foreach ([$old,$next,$central] as $db) $db->exec('ROLLBACK');
    rmSave($directory.'/merge-started.json',$summary+['started_at'=>gmdate(DATE_ATOM)]);
    $backup = ['tables'=>[],'registry_before'=>rpJson($namespace.'/imported-media.json'),'media_updates'=>$media['updates']];
    foreach (array_unique(array_merge(array_column($operations,'table'),$staleTables,['users','notification_delivery_attempts'])) as $table) $backup['tables'][$table] = rfRows($next,$table);
    rmSave($directory.'/merge-before.json',$backup);
    $next->beginTransaction();
    try {
        foreach ($operations as $operation) rfWrite($next,$operation);
        foreach ($staleTables as $table) $next->exec('DELETE FROM `'.$table.'`');
        $next->exec('UPDATE users SET fcm_token=NULL,remember_token=NULL');
        foreach ($media['updates'] as $update) {
            rpAssert(in_array($update['table'].'.'.$update['column'],RM_PUBLIC,true) && isset($media['registry']['references'][$update['after']]),'merge_media_update_scope_changed');
            $row = rpSelect($next,'SELECT `'.$update['column'].'` AS value FROM `'.$update['table'].'` WHERE id=? FOR UPDATE',[$update['id']]);
            rpAssert(count($row) === 1 && $row[0]['value'] === $update['before'],'merge_catalog_value_changed');
            $query = $next->prepare('UPDATE `'.$update['table'].'` SET `'.$update['column'].'`=? WHERE id=?'); $query->execute([$update['after'],$update['id']]);
        }
        $unchanged = $input['snapshot'];
        foreach (array_merge(RF_SOCIAL,RF_UNION,RF_STALE,['app_settings']) as $table) unset($unchanged['tables'][$table]);
        // Revoking imported legacy devices intentionally detaches historical
        // delivery receipts through the verified SET NULL FK. Keep every
        // receipt/count/other numeric total; expect this one metadata sum to 0.
        $unchanged['tables']['notification_delivery_attempts']['numeric_sums']['admin_device_token_id'] = '0';
        fqVerify($next,$unchanged,true);
        // Promote new immutable files only. Existing files are never overwritten.
        foreach ($media['files'] as $relative => $file) {
            rpAssert(!str_contains($relative,'..') && !str_contains($relative,'\\') && !str_starts_with($relative,'/'),'merge_media_target_invalid');
            $source = $directory.'/media-delta-files/'.$relative; $destination = $namespace.'/'.$relative; $parent = $namespace;
            foreach (explode('/',dirname($relative)) as $component) { $parent .= '/'.$component; rpAssert(!is_link($parent),'merge_media_parent_linked'); if (!is_dir($parent)) rpAssert(mkdir($parent,0700),'merge_media_parent_failed'); rpAssert(realpath($parent) === $parent,'merge_media_parent_changed'); }
            rpAssert(!is_link($source) && is_file($source) && filesize($source) === $file['bytes'] && hash_file('sha256',$source) === $file['sha256'] && !is_link($destination),'merge_staged_media_changed');
            if (!file_exists($destination)) rpAssert(rename($source,$destination),'merge_media_promotion_failed');
            rpAssert(is_file($destination) && realpath($destination) === $destination && hash_file('sha256',$destination) === $file['sha256'],'merge_promoted_media_changed');
        }
        $registryBytes = json_encode($media['registry'],JSON_THROW_ON_ERROR); rpAssert(strlen($registryBytes) <= 4*1024*1024,'merge_registry_too_large');
        $temporary = $namespace.'/imported-media-'.bin2hex(random_bytes(8)).'.json'; rmSave($temporary,$media['registry']);
        rpAssert(hash_file('sha256',$namespace.'/imported-media.json') === $media['registry_before_sha256'] && rename($temporary,$namespace.'/imported-media.json'),'merge_registry_promotion_failed');
        $next->commit();
    } catch (Throwable $error) { if ($next->inTransaction()) $next->rollBack(); throw $error; }
    $summary['merged'] = true; $summary['completed_at'] = gmdate(DATE_ATOM);
    rmSave($directory.'/merge-complete.json',$summary); echo json_encode($summary,JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    $table = $GLOBALS['fqVerificationTable'] ?? null;
    echo json_encode(['error'=>preg_match('/^[a-z_]{1,90}$/D',$error->getMessage()) ? $error->getMessage() : 'refresh_merge_failed','type'=>get_class($error),
        'verification_table'=>is_string($table) && preg_match('/^[a-z_]+$/D',$table) ? $table : null,'application_binding_changed'=>false],JSON_THROW_ON_ERROR).PHP_EOL; exit(3);
}
