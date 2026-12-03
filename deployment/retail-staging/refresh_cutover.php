<?php
declare(strict_types=1);

function rcUuid(string $seed): string {
    $h = hash('sha256',$seed); return substr($h,0,8).'-'.substr($h,8,4).'-4'.substr($h,13,3).'-a'.substr($h,17,3).'-'.substr($h,20,12);
}
function rcAtomic(string $path,string $bytes): void {
    rpAssert(!is_link($path) && realpath(dirname($path)) === dirname($path),'cutover_file_scope_changed');
    $temporary = $path.'.next-'.bin2hex(random_bytes(8)); $handle = fopen($temporary,'x'); rpAssert(is_resource($handle),'cutover_file_unavailable'); chmod($temporary,0600);
    rpAssert(fwrite($handle,$bytes) === strlen($bytes),'cutover_file_incomplete'); fflush($handle); fclose($handle);
    rpAssert(rename($temporary,$path),'cutover_file_promotion_failed');
}
function rcSql(PDO $db,string $sql,array $args=[]): int { $query = $db->prepare($sql); $query->execute($args); return $query->rowCount(); }
if (defined('RC_LIBRARY_ONLY')) return;
$committed = false; $claimBefore = null; $shimBefore = null; $markerCreated = false;
try {
    umask(0077); ini_set('display_errors','0'); ini_set('log_errors','0'); $input = $envelope['payload'] ?? [];
    if (!in_array($input['cutover_action'] ?? '',['preview','apply'],true)) throw new RuntimeException('explicit_cutover_action_required');
    if (($input['source_frozen'] ?? false) !== true) throw new RuntimeException('confirmed_source_freeze_required');
    define('RP_LIBRARY_ONLY',true); eval(base64_decode($envelope['review_library'],true));
    define('RM_LIBRARY_ONLY',true); eval(base64_decode($envelope['media_library'],true));
    define('RF_LIBRARY_ONLY',true); eval(base64_decode($envelope['merge_library'],true));
    define('FQ_LIBRARY_ONLY',true); eval(base64_decode($envelope['quarantine_library'],true));
    extract(rpOpenReview($input),EXTR_SKIP);
    rpAssert(($input['snapshot']['source_sha256'] ?? '') === RP_SOURCE,'cutover_snapshot_changed');
    $mergeDone = rpJson($directory.'/merge-complete.json');
    rpAssert(($mergeDone['merged'] ?? false) === true,'completed_merge_required');
    $merge = rpJson($directory.'/merge-plan-'.$mergeDone['review'].'.json');
    rpAssert(hash('sha256',json_encode($merge,JSON_THROW_ON_ERROR)) === $mergeDone['review'],'cutover_merge_receipt_changed');
    $media = rpJson($directory.'/media-delta-plan-'.$merge['media_review'].'.json');
    rpAssert(hash('sha256',json_encode($media,JSON_THROW_ON_ERROR)) === $merge['media_review'],'cutover_media_plan_changed');
    rpAssert(hash_file('sha256',$media['namespace'].'/imported-media.json') === hash('sha256',json_encode($media['registry'],JSON_THROW_ON_ERROR)),'cutover_media_registry_changed');
    foreach ($media['files'] as $relative => $file) rpAssert(!is_link($media['namespace'].'/'.$relative) && is_file($media['namespace'].'/'.$relative)
        && filesize($media['namespace'].'/'.$relative) === $file['bytes'] && hash_file('sha256',$media['namespace'].'/'.$relative) === $file['sha256'],'cutover_owned_media_changed');
    rpAssert(!is_file($directory.'/cutover-started.json') && !is_file($directory.'/cutover-complete.json'),'prior_cutover_requires_review');
    if ($input['cutover_action'] === 'apply') {
        $lockPath = RP_ROOT.'/shared/retail-runtime-push.lock'; rpAssert(!is_link($lockPath),'cutover_runner_lock_linked');
        $runtimeLock = fopen($lockPath,'c'); rpAssert($runtimeLock !== false && flock($runtimeLock,LOCK_EX|LOCK_NB),'cutover_runner_busy');
        rpAssert((int)rpSelect($central,'SELECT GET_LOCK(?,5) AS acquired',['retail-store:'.RP_STORE])[0]['acquired'] === 1,'cutover_store_busy');
        foreach ([$old,$next,$central] as $db) { $db->exec('ROLLBACK'); $db->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY'); }
    }
    rfVerifyPrevious($old,$input['previous_snapshot'] ?? []);
    $expected = $input['snapshot'];
    foreach (array_merge(RF_SOCIAL,RF_UNION,RF_STALE,['app_settings']) as $table) unset($expected['tables'][$table]);
    $expected['tables']['notification_delivery_attempts']['numeric_sums']['admin_device_token_id'] = '0';
    fqVerify($next,$expected,true);
    $tail = [];
    foreach (array_merge(RF_SOCIAL,RF_UNION) as $table) $tail = array_merge($tail,rfUnion($table,rfRows($old,$table),rfRows($next,$table)));
    foreach (rpSelect($old,"SELECT * FROM app_settings WHERE `key` LIKE 'platform_meta_poll_%' ORDER BY id") as $row) {
        $before = rpSelect($next,'SELECT * FROM app_settings WHERE `key`=?',[$row['key']]); rpAssert(count($before) === 1,'cutover_poll_setting_missing');
        $row['id'] = $before[0]['id']; if ($row !== $before[0]) $tail[] = ['table'=>'app_settings','before'=>$before[0],'after'=>$row];
    }
    foreach (RF_OUTBOX as $table) rpAssert((int)$old->query('SELECT COUNT(*) FROM `'.$table.'`')->fetchColumn() === 0,'cutover_pending_outbox_requires_review');
    rpAssert(rpSelect($central,"SELECT id FROM platform_task_runs WHERE store_id=? AND status='running'",[RP_STORE]) === []
        && rpSelect($central,"SELECT id FROM tenant_operation_runs WHERE store_id=? AND status IN ('queued','running')",[RP_STORE]) === [],'cutover_running_operation');
    $state = ['store'=>rpSelect($central,'SELECT * FROM stores WHERE id=?',[RP_STORE])[0],
        'memberships'=>rpSelect($central,'SELECT * FROM store_memberships WHERE store_id=? ORDER BY id',[RP_STORE]),
        'tokens'=>rpSelect($central,'SELECT * FROM platform_personal_access_tokens WHERE store_id=? ORDER BY id',[RP_STORE]),
        'devices'=>rpSelect($central,'SELECT * FROM platform_push_devices WHERE store_id=? ORDER BY id',[RP_STORE]),
        'queued_runs'=>rpSelect($central,"SELECT * FROM platform_task_runs WHERE store_id=? AND status='queued' ORDER BY id",[RP_STORE])];
    foreach ($state['memberships'] as $member) if ($member['status'] === 'active') {
        $user = rpSelect($next,'SELECT email,password,type,is_blocked,deleted_at FROM users WHERE id=?',[$member['tenant_user_id']]);
        $account = rpSelect($central,'SELECT email,password,status FROM platform_users WHERE id=?',[$member['platform_user_id']]);
        rpAssert(count($user) === 1 && count($account) === 1 && strtolower(trim($user[0]['email'])) === strtolower(trim($account[0]['email']))
            && hash_equals($user[0]['password'],$account[0]['password']) && $account[0]['status'] === 'active' && !$user[0]['is_blocked'] && $user[0]['deleted_at'] === null,'cutover_account_identity_changed');
        rpAssert(!in_array((int)$member['tenant_user_id'],[12,70],true) || $member['role'] === 'owner','cutover_owner_role_changed');
    }
    $claimPath = RP_ROOT.'/shared/database-claim.json';
    rpAssert(($claim['databases']['doctor_bike_preview']['database'] ?? '') === RP_OLD,'cutover_old_claim_changed');
    $entry = RP_ROOT.'/shared/retail-runtime-push-18abed8ea7ffc5cff6490b3d37e01e7d92766782dd71ca3016bd37694b6dc9ed.php';
    $beforeRunner = base64_decode($input['before_runner'],true); $afterRunner = base64_decode($input['after_runner'],true);
    rpAssert(is_string($beforeRunner) && hash('sha256',$beforeRunner) === '1827360e309400d06938c3f698c05ce293881807e35b2c1b268106d4baf3f200'
        && substr_count($beforeRunner,"'doctor_bike_preview' => '".RP_OLD."'") === 1
        && $afterRunner === str_replace("'doctor_bike_preview' => '".RP_OLD."'","'doctor_bike_preview' => '".RP_NEXT."'",$beforeRunner),'cutover_runner_payload_changed');
    $beforePath = RP_ROOT.'/shared/retail-runtime-push-'.hash('sha256',$beforeRunner).'.php';
    rpAssert(!is_link($entry) && !is_link($beforePath) && file_get_contents($beforePath) === $beforeRunner && file_get_contents($entry) === $input['before_shim'],'cutover_current_runner_changed');
    $afterHash = hash('sha256',$afterRunner); $afterPath = RP_ROOT.'/shared/retail-runtime-push-'.$afterHash.'.php';
    $marker = ['resource_uuid'=>rcUuid(RP_SOURCE.':resource:'.RP_STORE),'store_uuid'=>RP_STORE];
    $plan = ['source_sha256'=>RP_SOURCE,'merge_review'=>$mergeDone['review'],'state_sha256'=>hash('sha256',json_encode($state,JSON_THROW_ON_ERROR)),
        'claim_sha256'=>hash_file('sha256',$claimPath),'runner_before_sha256'=>hash('sha256',$input['before_shim']),'runner_after_sha256'=>$afterHash,'marker'=>$marker,'tail_operations'=>$tail];
    $review = hash('sha256',json_encode($plan,JSON_THROW_ON_ERROR));
    $planPath = $directory.'/cutover-plan-'.$review.'.json'; if (!is_file($planPath)) rmSave($planPath,$plan); else rpAssert(rpJson($planPath) === $plan,'cutover_plan_changed');
    $summary = ['review'=>$review,'from_database'=>RP_OLD,'to_database'=>RP_NEXT,'tail_operations'=>count($tail),'memberships_preserved'=>count($state['memberships']),
        'tokens_to_revoke'=>count($state['tokens']),'devices_to_revoke'=>count($state['devices']),'queued_runs_to_close'=>count($state['queued_runs']),'runner_sha256'=>$afterHash,
        'original_accessed'=>false,'previous_database_preserved'=>true,'application_bound'=>false];
    if ($input['cutover_action'] === 'preview') { foreach ([$old,$next,$central] as $db) $db->exec('ROLLBACK'); echo json_encode($summary,JSON_THROW_ON_ERROR).PHP_EOL; exit; }
    rpAssert(is_string($input['review'] ?? null) && hash_equals($review,$input['review']),'reviewed_cutover_plan_changed');
    foreach ([$old,$next,$central] as $db) $db->exec('ROLLBACK');
    rmSave($directory.'/cutover-started.json',$summary+['started_at'=>gmdate(DATE_ATOM)]);
    $claimBefore = file_get_contents($claimPath); $shimBefore = file_get_contents($entry);
    rmSave($directory.'/cutover-before.json',['central'=>$state,'claim'=>$claim,'cron_entry_base64'=>base64_encode($shimBefore)]);
    rpAssert($next->query("SHOW TABLES LIKE '_retail_platform_identity'")->fetchAll() === [],'cutover_target_marker_exists');
    $next->beginTransaction(); try { foreach ($tail as $operation) rfWrite($next,$operation); $next->commit(); } catch (Throwable $error) { if ($next->inTransaction()) $next->rollBack(); throw $error; }
    $next->exec('CREATE TABLE _retail_platform_identity (resource_uuid CHAR(36) PRIMARY KEY,store_uuid CHAR(36) NOT NULL) ENGINE=InnoDB'); $markerCreated = true;
    rcSql($next,'INSERT INTO _retail_platform_identity(resource_uuid,store_uuid) VALUES (?,?)',array_values($marker));
    if (file_exists($afterPath)) rpAssert(!is_link($afterPath) && file_get_contents($afterPath) === $afterRunner,'cutover_immutable_runner_changed'); else rcAtomic($afterPath,$afterRunner);
    $central->beginTransaction();
    rpAssert(rpSelect($central,'SELECT * FROM stores WHERE id=? FOR UPDATE',[RP_STORE])[0] === $state['store'],'cutover_store_changed_before_commit');
    $newProfile = ['driver'=>'mysql','host'=>'localhost','port'=>3306,'database'=>RP_NEXT,'username'=>RP_NEXT,'password'=>$input['database']['password']];
    $encrypted = $cipher->encryptString(json_encode($newProfile,JSON_THROW_ON_ERROR)); $operationId = rcUuid(RP_SOURCE.':operation:'.RP_STORE);
    rcSql($central,"INSERT INTO tenant_operation_runs(id,store_id,kind,idempotency_key,status,step,attempts,details,started_at,finished_at,created_at,updated_at) VALUES (?,?,'provision',?,'succeeded','snapshot_refreshed',1,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP())",[$operationId,RP_STORE,'refresh-'.RP_SOURCE,json_encode(['source_sha256'=>RP_SOURCE,'previous_database'=>RP_OLD],JSON_THROW_ON_ERROR)]);
    rcSql($central,'INSERT INTO tenant_database_resources(id,store_id,operation_id,database_name,connection_config,database_created,created_at,updated_at) VALUES (?,?,?,?,?,1,UTC_TIMESTAMP(),UTC_TIMESTAMP())',[$marker['resource_uuid'],RP_STORE,$operationId,RP_NEXT,$encrypted]);
    rcSql($central,'UPDATE stores SET database_name=?,connection_config=?,updated_at=UTC_TIMESTAMP() WHERE id=?',[RP_NEXT,$encrypted,RP_STORE]);
    $revoked = rcSql($central,'DELETE FROM platform_personal_access_tokens WHERE store_id=?',[RP_STORE]);
    $devices = rcSql($central,'DELETE FROM platform_push_devices WHERE store_id=?',[RP_STORE]);
    foreach ($state['memberships'] as $member) rcSql($central,'UPDATE store_memberships SET auth_version=?,updated_at=UTC_TIMESTAMP() WHERE id=? AND store_id=?',[rcUuid($review.':membership:'.$member['id']),$member['id'],RP_STORE]);
    rcSql($central,"UPDATE platform_task_runs SET status='failed',error_code='snapshot_refreshed',finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE store_id=? AND status='queued'",[RP_STORE]);
    $newClaim = $claim; $newClaim['databases']['doctor_bike_preview'] = ['database'=>RP_NEXT,'username'=>RP_NEXT]+$marker;
    rcAtomic($claimPath,json_encode($newClaim,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)); rcAtomic($entry,$input['after_shim']);
    rpAssert(rpSelect($next,'SELECT resource_uuid,store_uuid FROM _retail_platform_identity') === [$marker],'cutover_marker_verification_failed');
    $central->commit(); $committed = true;
    $summary['application_bound'] = true; $summary['revoked_tokens'] = $revoked; $summary['revoked_devices'] = $devices; $summary['completed_at'] = gmdate(DATE_ATOM);
    rmSave($directory.'/cutover-complete.json',$summary); echo json_encode($summary,JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    if (!$committed) {
        if (isset($central) && $central instanceof PDO && $central->inTransaction()) $central->rollBack();
        if (is_string($claimBefore)) rcAtomic($claimPath,$claimBefore);
        if (is_string($shimBefore)) rcAtomic($entry,$shimBefore);
        if ($markerCreated && isset($next,$marker) && rpSelect($next,'SELECT resource_uuid,store_uuid FROM _retail_platform_identity') === [$marker]) $next->exec('DROP TABLE _retail_platform_identity');
    }
    echo json_encode(['error'=>preg_match('/^[a-z_]{1,90}$/D',$error->getMessage()) ? $error->getMessage() : 'refresh_cutover_failed',
        'type'=>get_class($error),'application_bound'=>$committed,'sql_state'=>$error instanceof PDOException ? ($error->errorInfo[0] ?? null) : null],JSON_THROW_ON_ERROR).PHP_EOL; exit(3);
}
