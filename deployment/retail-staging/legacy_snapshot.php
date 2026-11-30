<?php
declare(strict_types=1);

// Standalone, explicitly named quarantine. Never boots Laravel or legacy jobs.
ini_set('display_errors', '0');
ini_set('log_errors', '0');
umask(0077);
const LS_ROOT = '/home/u227071417/retail-platform-staging';
const LS_DATABASE = 'u227071417_rp_drbike_new';
const LS_RECOVERY_HELPER = '__RECOVERY_HASH__';
const LS_MIGRATIONS = [
    '2026_11_20_000001_complete_tenant_baseline_columns',
    '2026_11_22_000001_create_online_store_customer_sessions',
    '2026_11_22_000002_create_online_store_customer_cart_lines',
    '2026_11_22_000003_create_online_store_customer_checkout_quotes',
    '2026_11_22_000004_create_online_store_customer_support_requests',
    '2026_11_22_000005_create_online_store_customer_address_requests',
    '2026_11_22_000006_create_online_store_customer_recovery',
    '2026_11_22_000007_create_online_store_customer_cancellations',
    '2026_11_23_000001_create_online_store_customer_review_requests',
    '2026_11_23_000002_add_storefront_public_information',
    '2026_11_23_000003_add_minimum_sale_quantity_to_store_listings',
    '2026_11_23_000004_create_storefront_cart_merge_receipts',
    '2026_11_23_000005_add_storefront_sale_policy',
    '2026_11_23_000006_add_coupon_pricing_snapshot',
    '2026_11_23_000007_add_partner_address_shiply_mode',
    '2026_11_23_000008_create_online_store_customer_images',
    '2026_11_23_000009_create_storefront_engagement_receipts',
    '2026_11_29_000001_create_employee_attendance_requests_table',
    '2026_11_29_000002_create_employee_operation_requests_table',
    '2026_11_29_000003_create_employee_push_outbox_table',
    '2026_11_29_000004_create_employee_identity_outbox_table',
];
function lsAssert(bool $ok, string $code): void { if (!$ok) throw new RuntimeException($code); }
function lsSave(string $path, array $value): void {
    lsAssert(!file_exists($path) && !is_link($path), 'new_private_file_required');
    $file=fopen($path,'x'); lsAssert($file!==false,'private_file_unavailable');
    $json=json_encode($value,JSON_THROW_ON_ERROR);
    lsAssert(fwrite($file,$json)===strlen($json),'private_file_write_failed');
    fclose($file); chmod($path,0600);
}
function lsConnect(array $profile): PDO {
    return new PDO('mysql:host=localhost;dbname='.LS_DATABASE.';charset=utf8mb4',
        LS_DATABASE,$profile['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_TIMEOUT=>15]);
}
function lsCounts(PDO $db, array $manifest, bool $adapted=false): array {
    $names=array_column($db->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM),0);
    $expected=array_keys($manifest['tables']); sort($names); sort($expected);
    lsAssert($adapted ? array_diff($expected,$names)===[] : $names===$expected,'restored_table_set_mismatch');
    $counts=[];
    foreach($manifest['tables'] as $table=>$spec) {
        if($adapted && $table==='migrations') continue;
        $GLOBALS['lsVerificationTable']=$table;
        lsAssert(preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D',$table)===1,'invalid_table_name');
        $columns=$db->query('SHOW COLUMNS FROM `'.$table.'`')->fetchAll(PDO::FETCH_COLUMN);
        $originalColumns=$spec['columns'];
        if($adapted) foreach(['maintenance'=>['reciept_time','receipt_time'],'pictures'=>['img','file']] as $name=>[$old,$current]) {
            if($table===$name && !in_array($old,$columns,true) && in_array($old,$originalColumns,true))
                $originalColumns=array_map(fn($column)=>$column===$old?$current:$column,$originalColumns);
        }
        lsAssert($adapted ? array_diff($originalColumns,$columns)===[] : $columns===$originalColumns,'restored_columns_mismatch');
        $count=(int)$db->query('SELECT COUNT(*) FROM `'.$table.'`')->fetchColumn();
        lsAssert($count===$spec['rows'],'restored_row_count_mismatch');
        if($spec['numeric_sums']??[]) {
            $parts=[];
            foreach($spec['numeric_sums'] as $column=>$expectedSum) {
                lsAssert(in_array($column,$columns,true) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D',$column)===1
                    && is_string($expectedSum) && preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/D',$expectedSum)===1,'invalid_numeric_verification');
                // MySQL evaluates exact DECIMAL comparison; PHP floats never hold financial totals.
                $parts[]='(COALESCE(SUM(`'.$column.'`),0) = CAST('.$db->quote($expectedSum).' AS DECIMAL(65,20)))';
            }
            $sums=$db->query('SELECT '.implode(',',$parts).' FROM `'.$table.'`')->fetch(PDO::FETCH_NUM);
            lsAssert(!in_array(false,array_map(fn($value)=>(int)$value===1,$sums),true),'restored_numeric_sum_mismatch');
        }
        $counts[$table]=$count;
        lsAssert(isset($spec['index_names'],$spec['foreign_key_names']),'schema_key_manifest_required');
        $indexes=$db->query('SHOW INDEX FROM `'.$table.'`')->fetchAll(PDO::FETCH_ASSOC);
        $indexNames=array_values(array_unique(array_column($indexes,'Key_name')));sort($indexNames);
        $expectedIndexes=$spec['index_names'];sort($expectedIndexes);
        lsAssert($adapted ? array_diff($expectedIndexes,$indexNames)===[] : $indexNames===$expectedIndexes,'restored_index_set_mismatch');
        $query=$db->prepare('SELECT CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=? AND TABLE_NAME=?');
        $query->execute([LS_DATABASE,$table]);$foreignKeys=$query->fetchAll(PDO::FETCH_COLUMN);sort($foreignKeys);
        $expectedForeigns=$spec['foreign_key_names'];sort($expectedForeigns);
        lsAssert($foreignKeys===$expectedForeigns,'restored_foreign_key_set_mismatch');
    }
    return $counts;
}
function lsSchema(PDO $db, array $manifest, array $input, string $directory): array {
    $release=$input['release']['private_release']??'';
    lsAssert(preg_match('~^'.preg_quote(LS_ROOT,'~').'/releases/[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}-[a-f0-9]{8}$~D',$release)===1
        && realpath($release)===$release,'claimed_release_required');
    lsAssert(json_decode(file_get_contents($release.'/staging-release.json'),true,64,JSON_THROW_ON_ERROR)===$input['release'],'release_manifest_mismatch');
    $active=json_decode(file_get_contents(LS_ROOT.'/shared/active-release.json'),true,16,JSON_THROW_ON_ERROR);
    lsAssert(($active['release']??'')===basename($release),'active_release_changed');
    lsAssert(array_keys($input['migrations']??[])===LS_MIGRATIONS,'additional_migration_scope');
    foreach($input['migrations'] as $name=>$digest) {
        $path=$release.'/database/migrations/'.$name.'.php';
        lsAssert(is_file($path) && !is_link($path) && hash_file('sha256',$path)===$digest,'migration_source_mismatch');
    }
    $ran=$db->query('SELECT migration FROM migrations ORDER BY migration')->fetchAll(PDO::FETCH_COLUMN);
    lsAssert(count(array_diff($manifest['migrations'],$ran))===0,'source_migration_history_lost');
    $pending=array_values(array_diff(LS_MIGRATIONS,$ran));
    $report=['pending_migrations'=>$pending,'additional_migration_count'=>count(LS_MIGRATIONS),
        'original_migration_history_preserved'=>true,'application_bound'=>false,'legacy_jobs_executed'=>false];
    if($input['action']==='schema-plan') return $report;
    if($input['action']==='schema-verify' || is_file($directory.'/schema-complete.json')) {
        lsAssert($pending===[],'additional_schema_incomplete');
        $counts=lsCounts($db,$manifest,true);
        return $report+['original_business_counts_verified'=>true,'original_numeric_totals_verified'=>true,
            'original_schema_keys_preserved'=>true,'business_rows'=>array_sum($counts),'table_count'=>(int)$db->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchColumn()];
    }
    lsAssert($pending===LS_MIGRATIONS,'unexpected_partial_migration_state');
    lsAssert(!file_exists($directory.'/schema-started.json'),'partial_schema_attempt_requires_review');
    lsCounts($db,$manifest);
    // The pinned SQL archive and finalized raw-copy report remain immutable
    // recovery artifacts before any DDL. No application configuration is loaded.
    lsSave($directory.'/schema-started.json',['database'=>LS_DATABASE,'source_sha256'=>$manifest['source_sha256'],
        'migrations'=>$input['migrations'],'started_at'=>gmdate(DATE_ATOM)]);
    require $release.'/vendor/autoload.php';
    $container=new Illuminate\Container\Container;
    Illuminate\Support\Facades\Facade::setFacadeApplication($container);
    $connection=new Illuminate\Database\MySqlConnection($db,LS_DATABASE,'',['name'=>'quarantine','driver'=>'mysql']);
    $schema=$connection->getSchemaBuilder();
    $schema->blueprintResolver(fn($connection,$table,$callback)=>new Illuminate\Database\Schema\Blueprint($connection,$table,$callback));
    Illuminate\Support\Facades\Schema::swap($schema);
    Illuminate\Support\Facades\DB::swap($connection);
    $batch=(int)$db->query('SELECT MAX(batch) FROM migrations')->fetchColumn()+1;
    foreach(LS_MIGRATIONS as $name) {
        $GLOBALS['lsVerificationTable']=$name;
        (require $release.'/database/migrations/'.$name.'.php')->up();
        $query=$db->prepare('INSERT INTO migrations (migration,batch) VALUES (?,?)');$query->execute([$name,$batch]);
    }
    $counts=lsCounts($db,$manifest,true);
    $report=array_replace($report,['pending_migrations'=>[],'applied_migrations'=>LS_MIGRATIONS,
        'original_business_counts_verified'=>true,'original_numeric_totals_verified'=>true,
        'original_schema_keys_preserved'=>true,'business_rows'=>array_sum($counts),
        'table_count'=>(int)$db->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchColumn(),
        'completed_at'=>gmdate(DATE_ATOM)]);
    lsSave($directory.'/schema-complete.json',$report);
    return $report;
}
function lsReadiness(PDO $db, string $directory, bool $copy=false, ?int $accountFreeBytes=null, bool $streamedOffsite=false): array {
    $types=$db->query('SELECT type,COUNT(*) AS total FROM users GROUP BY type')->fetchAll(PDO::FETCH_ASSOC);
    $staff=$db->query("SELECT id,email,password,type,is_blocked,deleted_at FROM users WHERE type IN ('admin','employee','inventory') ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    $summary=['staff'=>count($staff),'active'=>0,'blocked_or_deleted'=>0,'invalid_email'=>0,
        'unsupported_password'=>0,'duplicate_normalized_email'=>0,'employee_detail_not_unique'=>0,'suspended_employees'=>0,
        'eligible_admin'=>0,'eligible_employee'=>0,'eligible_inventory'=>0];
    $emails=[];
    foreach($staff as $user) {
        $active=!$user['is_blocked'] && $user['deleted_at']===null;
        $summary[$active?'active':'blocked_or_deleted']++;
        $email=strtolower(trim((string)$user['email']));
        if(!filter_var($email,FILTER_VALIDATE_EMAIL)) $summary['invalid_email']++;
        $emails[$email]=($emails[$email]??0)+1;
        if(!in_array(password_get_info($user['password'])['algoName'],['bcrypt','argon2i','argon2id'],true)) $summary['unsupported_password']++;
        if($user['type']==='employee') {
            $query=$db->prepare('SELECT id,is_suspended,deleted_at FROM employee_details WHERE user_id=?');$query->execute([$user['id']]);
            $details=$query->fetchAll(PDO::FETCH_ASSOC);
            if(count($details)!==1) $summary['employee_detail_not_unique']++;
            if(count($details)===1 && ($details[0]['is_suspended'] || $details[0]['deleted_at']!==null)) $summary['suspended_employees']++;
            if($active && count($details)===1 && !$details[0]['is_suspended'] && $details[0]['deleted_at']===null) $summary['eligible_employee']++;
        } elseif($active) $summary['eligible_'.$user['type']]++;
    }
    foreach($emails as $count) if($count>1) $summary['duplicate_normalized_email']++;
    $fields=[
        'employee_details'=>['employee_img'=>'EmployeeImages','document_img'=>'EmployeeDocumetImages'],
        'employee_tasks'=>['employee_img'=>'EmployeeTasksImages','admin_img'=>'AdminEmployeeTasksImages','audio'=>'employeeTasksAudio'],
        'employee_task_templates'=>['admin_img'=>'AdminEmployeeTasksImages','audio'=>'employeeTasksAudio'],
        'employee_task_occurrences'=>['employee_img'=>'EmployeeTasksImages','admin_img'=>'AdminEmployeeTasksImages','audio'=>'employeeTasksAudio'],
        'employee_task_occurrence_subtasks'=>['employee_img'=>'EmployeeSubTasks/EmployeeImages','admin_img'=>'EmployeeSubTasks/AdminImages'],
        'employee_task_template_subtasks'=>['admin_img'=>'EmployeeSubTasks/AdminImages'],
        'sub_employee_tasks'=>['employee_img'=>'EmployeeSubTasks/EmployeeImages','admin_img'=>'EmployeeSubTasks/AdminImages'],
        'employee_signatures'=>['original_path'=>'EmployeeSignatures/Originals','processed_path'=>'EmployeeSignatures/Processed'],
        'salary_payment_items'=>['employee_signature_path'=>'SalaryReceipts/Signatures','employee_signature_original_path'=>'SalaryReceipts/SignatureOriginals'],
    ];
    $references=[];$unresolved=0;$unresolvedShapes=[];
    $allowed=array_merge(...array_map(fn($columns)=>array_values($columns),array_values($fields)));
    $walk=function($value,string $folder) use (&$walk,&$references,&$unresolved,&$unresolvedShapes,$allowed):void {
        if($value===null || $value==='' || $value==='[]' || $value==='null') return;
        if(is_array($value)) { foreach($value as $entry) $walk($entry,$folder);return; }
        if(!is_string($value)) {$unresolved++;return;}
        $json=json_decode($value,true);
        if(is_array($json)) {$walk($json,$folder);return;}
        $url=parse_url($value); if($url===false || (isset($url['host']) && !in_array(strtolower($url['host']),['dr-bike.shop','www.dr-bike.shop'],true))) {$unresolved++;return;}
        $path=ltrim(rawurldecode($url['path']??''),'/');
        if(str_starts_with($path,'public/'))$path=substr($path,7);
        if(!str_contains($path,'/'))$path=$folder.'/'.$path;
        if(!in_array(dirname($path),$allowed,true) || strlen(basename($path))>255
            || !preg_match('/^[A-Za-z0-9_\x{0660}-\x{0669}\x{06f0}-\x{06f9}-](?:[A-Za-z0-9_. \x{0660}-\x{0669}\x{06f0}-\x{06f9}-]{0,253}[A-Za-z0-9_.\x{0660}-\x{0669}\x{06f0}-\x{06f9}-])?$/Du',basename($path))
            || in_array(basename($path),['.','..'],true)) {$unresolved++;$unresolvedShapes[]=['folder'=>$folder,'bytes'=>strlen($value),
                'json_scalar'=>json_last_error()===JSON_ERROR_NONE,'has_spaces'=>str_contains($path,' '),
                'extension'=>pathinfo($path,PATHINFO_EXTENSION),'unexpected_filename_bytes'=>array_values(array_unique(array_map('ord',
                    str_split(preg_replace('/[A-Za-z0-9_. -]/','',basename($path)))))),
                'sha256'=>hash('sha256',$value)];return;}
        $references[$path]=true;
    };
    foreach($fields as $table=>$columns) foreach($columns as $column=>$folder) {
        $rows=$db->query('SELECT `'.$column.'` FROM `'.$table.'` WHERE `'.$column.'` IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN);
        foreach($rows as $value)$walk($value,$folder);
    }
    // Inspect source files only. No original DB connection, file copy or writes.
    $original='/home/u227071417/domains/dr-bike.shop/public_html';
    $existing=0;$missing=0;$ambiguous=0;$bytes=0;$inventory=[];
    foreach(array_keys($references) as $relative) {
        $candidates=[];
        // The original repository's hosting README pins its Laravel public root.
        foreach([$original.'/dr-bike/public/'.$relative,$original.'/'.$relative,$original.'/public/'.$relative] as $path) {
            if(is_file($path) && !is_link($path) && realpath($path)===$path) $candidates[]=$path;
        }
        if(count($candidates)===1) {$existing++;$bytes+=filesize($candidates[0]);$inventory[$relative]=$candidates[0];}
        elseif(count($candidates)===0)$missing++;
        else $ambiguous++;
    }
    $oldReceipt=[];$receiptPath=$directory.'/employee-media-complete.json';
    if(is_file($receiptPath)) {
        lsAssert(!is_link($receiptPath),'private_media_receipt_required');
        $oldReceipt=json_decode(file_get_contents($receiptPath),true,64,JSON_THROW_ON_ERROR);
    }
    $alreadyCopiedBytes=0;
    foreach($oldReceipt as $name=>$metadata) if(isset($references[$name]))$alreadyCopiedBytes+=$metadata['bytes'];
    $additional=max(0,$bytes-$alreadyCopiedBytes);
    // Reserve the current full-backup verification peak as well as room for
    // the original site's normal writes. df is not the shared account quota.
    $requiredFree=$additional+3*($bytes+150*1024*1024)+2*1024*1024*1024;
    if($streamedOffsite)$requiredFree=$additional+(int)ceil($bytes*1.02)+150*1024*1024+2*1024*1024*1024;
    $copied=0;
    if($copy) {
        lsAssert($missing===0 && $ambiguous===0,'complete_media_sources_required');
        lsAssert($unresolved===0,'resolved_media_values_required');
        if($bytes>1024*1024*1024) {
            lsAssert($accountFreeBytes!==null && $accountFreeBytes>=$requiredFree,'verified_account_quota_headroom_required');
        }
        lsAssert(disk_free_space($directory)>$bytes+100*1024*1024,'media_copy_disk_space_required');
        $root=$directory.'/files/employee-media';
        foreach([$directory.'/files',$root] as $path) {
            lsAssert(!is_link($path),'private_media_link_rejected');
            if(!is_dir($path)) lsAssert(mkdir($path,0700),'private_media_directory_failed');
            lsAssert(realpath($path)===$path,'private_media_root_required');
        }
        $receipt=[];
        foreach($inventory as $relative=>$source) {
            $target=$root.'/'.$relative;
            $parent=$root;
            foreach(explode('/',dirname($relative)) as $component) {
                $parent.='/'.$component;lsAssert(!is_link($parent),'private_media_link_rejected');
                if(!is_dir($parent)) lsAssert(mkdir($parent,0700),'private_media_directory_failed');
                lsAssert(realpath($parent)===$parent,'private_media_directory_scope');
            }
            $before=stat($source);$digest=hash_file('sha256',$source);
            lsAssert($before['size']>0 && $before['size']<=512*1024*1024,'media_file_size_limit');
            lsAssert(!is_link($target),'private_media_link_rejected');
            if(!file_exists($target)) {
                $incoming=fopen($source,'rb');$outgoing=fopen($target,'x');
                lsAssert($incoming!==false && $outgoing!==false,'private_media_stream_failed');chmod($target,0600);
                try {lsAssert(stream_copy_to_stream($incoming,$outgoing)===$before['size'],'media_copy_incomplete');}
                finally {fclose($incoming);fclose($outgoing);}
            }
            clearstatcache(true,$source);clearstatcache(true,$target);$after=stat($source);
            lsAssert(is_file($target) && filesize($target)===$before['size'] && hash_file('sha256',$target)===$digest
                && $before['size']===$after['size'] && $before['mtime']===$after['mtime']
                && hash_file('sha256',$source)===$digest,'source_or_copied_media_changed');
            $receipt[$relative]=['bytes'=>$before['size'],'sha256'=>$digest];$copied++;
        }
        $path=$directory.'/employee-media-complete.json';
        if(is_file($path)) {
            lsAssert(!is_link($path),'private_media_receipt_required');
            $priorRaw=file_get_contents($path);$prior=json_decode($priorRaw,true,64,JSON_THROW_ON_ERROR);
            foreach($prior as $name=>$metadata)lsAssert(isset($receipt[$name]) && $receipt[$name]===$metadata,'prior_private_media_changed');
            if($prior!==$receipt) {
                $digest=hash('sha256',$priorRaw);$before=$directory.'/employee-media-before-'.$digest.'.json';
                if(!is_file($before))lsSave($before,$prior);
                $next=$directory.'/employee-media-next-'.bin2hex(random_bytes(8)).'.json';lsSave($next,$receipt);
                lsAssert(hash_file('sha256',$path)===$digest && rename($next,$path),'media_receipt_promotion_failed');
            }
        } else lsSave($path,$receipt);
    }
    return ['user_type_counts'=>$types,'identity_readiness'=>$summary,'employee_media'=>['unique_references'=>count($references),
        'existing'=>$existing,'missing'=>$missing,'ambiguous'=>$ambiguous,'unresolved_values'=>$unresolved,
        'unresolved_shapes'=>$unresolvedShapes,'source_bytes'=>$bytes,'private_copies_verified'=>$copied,
        'additional_copy_bytes'=>$additional,'required_account_free_bytes'=>$requiredFree,
        'backup_storage_mode'=>$streamedOffsite?'streamed-offsite':'server-full-verification',
        'full_archive_offsite_verification_required'=>$streamedOffsite],
        'original_files_read_only'=>true,'central_identities_changed'=>false,'application_bound'=>false];
}
function lsIdentityPlan(PDO $db, array $input, string $directory): array {
    $release=$input['release']['private_release']??'';
    lsAssert(preg_match('~^'.preg_quote(LS_ROOT,'~').'/releases/[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}-[a-f0-9]{8}$~D',$release)===1
        && realpath($release)===$release,'claimed_release_required');
    lsAssert(json_decode(file_get_contents($release.'/staging-release.json'),true,64,JSON_THROW_ON_ERROR)===$input['release'],'release_manifest_mismatch');
    $active=json_decode(file_get_contents(LS_ROOT.'/shared/active-release.json'),true,16,JSON_THROW_ON_ERROR);
    lsAssert(($active['release']??'')===basename($release),'active_release_changed');
    require_once $release.'/vendor/autoload.php';
    $env=Dotenv\Dotenv::parse(file_get_contents($release.'/.env'));
    lsAssert(($env['APP_ENV']??'')==='staging' && ($env['PLATFORM_MODE']??'')==='platform'
        && ($env['PLATFORM_DB_HOST']??'')==='localhost' && ($env['PLATFORM_DB_DATABASE']??'')==='u227071417_rp_central'
        && ($env['PLATFORM_DB_USERNAME']??'')==='u227071417_rp_central','central_staging_scope');
    $central=new PDO('mysql:host=localhost;dbname=u227071417_rp_central;charset=utf8mb4',
        'u227071417_rp_central',$env['PLATFORM_DB_PASSWORD'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $claim=json_decode(file_get_contents(LS_ROOT.'/shared/database-claim.json'),true,32,JSON_THROW_ON_ERROR);
    $marker=$central->query('SELECT resource_uuid,store_uuid FROM _retail_platform_identity')->fetchAll(PDO::FETCH_ASSOC);
    lsAssert(count($marker)===1 && $marker[0]['resource_uuid']===$claim['databases']['central']['resource_uuid'],'central_identity_mismatch');
    $store='11111111-1111-4111-8111-111111111111';
    $query=$central->prepare('SELECT id,database_name,connection_config FROM stores WHERE id=?');$query->execute([$store]);$row=$query->fetch(PDO::FETCH_ASSOC);
    lsAssert($row!==false && $row['database_name']==='u227071417_rp_bike','current_preview_database_changed');
    $users=$db->query("SELECT u.id,u.name,u.email,u.password,u.type,u.admin_sections FROM users u WHERE u.type IN ('admin','employee') AND u.is_blocked=0 AND u.deleted_at IS NULL AND (u.type='admin' OR EXISTS(SELECT 1 FROM employee_details e WHERE e.user_id=u.id AND e.is_suspended=0 AND e.deleted_at IS NULL)) ORDER BY u.id")->fetchAll(PDO::FETCH_ASSOC);
    $summary=['eligible'=>count($users),'employees'=>0,'full_admins'=>0,'limited_admins'=>0,
        'new_central_identities'=>0,'matching_central_identities'=>0,'central_identity_conflicts'=>0];
    $plan=[];$owners=['hazem'=>[],'mahmoud'=>[]];
    foreach($users as $user) {
        $full=false;
        if($user['type']==='admin') {
            $sections=$user['admin_sections']===null?null:json_decode($user['admin_sections'],true,32,JSON_THROW_ON_ERROR);
            $full=$sections===null;$summary[$full?'full_admins':'limited_admins']++;
        } else $summary['employees']++;
        if($user['type']==='admin') {
            $name=mb_strtolower(trim($user['name']));
            foreach(['hazem'=>['حازم','hazem'],'mahmoud'=>['محمود','mahmoud','mahmood','mahmud']] as $label=>$aliases) {
                foreach($aliases as $alias) if(str_contains($name,$alias)) {$owners[$label][]=(int)$user['id'];break;}
            }
        }
        $email=strtolower(trim($user['email']));
        $query=$central->prepare('SELECT id,password,status,is_super_admin FROM platform_users WHERE LOWER(email)=?');$query->execute([$email]);$identities=$query->fetchAll(PDO::FETCH_ASSOC);
        $conflict=count($identities)>1 || (count($identities)===1 && ($identities[0]['status']!=='active'
            || $identities[0]['is_super_admin'] || !hash_equals($identities[0]['password'],$user['password'])));
        if($conflict)$summary['central_identity_conflicts']++;
        else $summary[count($identities)===1?'matching_central_identities':'new_central_identities']++;
        $plan[]=['tenant_user_id'=>(int)$user['id'],'type'=>$user['type'],'full_admin'=>$full,
            'central_identity_id'=>count($identities)===1?$identities[0]['id']:null,'requires_review'=>$conflict,
            'local_credential_fingerprint'=>hash('sha256',$email.'|'.$user['password'])];
    }
    $query=$central->prepare('SELECT id,platform_user_id,tenant_user_id,role,status,auth_version FROM store_memberships WHERE store_id=? ORDER BY id');
    $query->execute([$store]);$members=$query->fetchAll(PDO::FETCH_ASSOC);
    $localIds=array_column($plan,'tenant_user_id');
    $collisions=count(array_filter($members,fn($member)=>in_array((int)$member['tenant_user_id'],$localIds,true)));
    $ownersMatched=count($owners['hazem'])===1 && count($owners['mahmoud'])===1 && $owners['hazem'][0]!==$owners['mahmoud'][0];
    $preview=['schema'=>1,'database'=>LS_DATABASE,'store_id'=>$store,'source_sha256'=>$input['snapshot']['source_sha256'],
        'store_profile_fingerprint'=>hash('sha256',$row['connection_config']),'identities'=>$plan,'current_memberships'=>$members,
        'summary'=>$summary,'current_membership_count'=>count($members),'local_id_collisions'=>$collisions,
        'owner_choice_required'=>!$ownersMatched,'selected_owners'=>$owners,'accounts_changed'=>false,'application_bound'=>false];
    $digest=hash('sha256',json_encode($preview,JSON_THROW_ON_ERROR));
    $path=$directory.'/identity-plan-'.$digest.'.json';
    if(!is_file($path))lsSave($path,$preview);
    return ['identity_plan_sha256'=>$digest,'identity_summary'=>$summary,'current_qa_membership_count'=>count($members),
        'local_id_collisions'=>$collisions,'owner_choice_required'=>$preview['owner_choice_required'],
        'selected_owner_matches'=>array_map('count',$owners),'selected_owner_ids'=>$ownersMatched?[$owners['hazem'][0],$owners['mahmoud'][0]]:[],
        'accounts_changed'=>false,'application_bound'=>false];
}
$stage='input';
try {
    $input = json_decode(stream_get_contents(STDIN), true, 32, JSON_THROW_ON_ERROR);
    $action=$input['action']??'';
    lsAssert(in_array($action,['preflight','import','verify','inspect','finalize','schema-plan','schema-apply','schema-verify','readiness','copy-employee-media','identity-plan','recovery-backup','recovery-restore','recovery-media-backup'],true), 'action_rejected');
    lsAssert(realpath(LS_ROOT.'/shared') === LS_ROOT.'/shared', 'private_root_required');
    $scope = json_decode(file_get_contents(LS_ROOT.'/scope.json'), true, 16, JSON_THROW_ON_ERROR);
    lsAssert($scope === ['schema'=>1, 'domain'=>'retail-platform.dr-bike.shop',
        'public_root'=>'/home/u227071417/domains/dr-bike.shop/public_html/retail-platform'], 'scope_mismatch');
    $profile = $input['database'] ?? [];
    lsAssert(($profile['name'] ?? '') === LS_DATABASE && ($profile['username'] ?? '') === LS_DATABASE
        && is_string($profile['password'] ?? null) && $profile['password'] !== '', 'named_quarantine_required');
    $stage='connection';
    $db = lsConnect($profile);
    lsAssert($db->query('SELECT DATABASE()')->fetchColumn() === LS_DATABASE, 'database_mismatch');
    $stage='account_scope'; $grants = $db->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN);
    foreach ($grants as $grant) {
        // The quarantine user must have no rights in the original or live tenants.
        // MariaDB renders literal underscores in database grants as escaped LIKE characters.
        $grant = str_replace(['\\_', '\\%'], ['_', '%'], $grant);
        lsAssert(preg_match('~^GRANT USAGE ON \*\.\* TO ~i', $grant) === 1
            || preg_match('~ ON `'.LS_DATABASE.'`\.\* TO ~i', $grant) === 1, 'account_not_database_confined');
    }
    $stage='schema_inspection'; $tables = $db->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM);
    $objects = [];
    foreach (['TRIGGERS'=>'TRIGGER_SCHEMA', 'EVENTS'=>'EVENT_SCHEMA', 'ROUTINES'=>'ROUTINE_SCHEMA'] as $table=>$column) {
        $query=$db->prepare('SELECT COUNT(*) FROM information_schema.'.$table.' WHERE '.$column.'=?');
        $query->execute([LS_DATABASE]); $objects[strtolower($table)] = (int)$query->fetchColumn();
    }
    $empty = count($tables) === 0 && array_sum($objects) === 0;
    $report=['action'=>$action,'read_only'=>in_array($action,['preflight','verify','inspect','schema-plan','schema-verify','readiness','identity-plan'],true),
        'database_writes'=>in_array($action,['import','schema-apply','recovery-restore'],true),'database'=>LS_DATABASE,
        'connection_verified'=>true,'account_confined'=>true,'table_count'=>count($tables),
        'objects'=>$objects,'empty'=>$empty,'application_binding_changed'=>false];
    if($action==='preflight') {
        echo json_encode($report,JSON_THROW_ON_ERROR).PHP_EOL; exit($empty?0:2);
    }
    $manifest=$input['snapshot']??[];
    $source='2b0efafe9de55384a7fbf0d1e01160b9ad77a406fe285197f973297b27aa48b3';
    lsAssert(($manifest['schema']??null)===1 && ($manifest['purpose']??null)==='quarantined_legacy_snapshot'
        && ($manifest['source_sha256']??'')===$source && ($manifest['source_bytes']??0)===127310738
        && ($manifest['table_count']??0)===296 && count($manifest['tables']??[])===296,'pinned_snapshot_required');
    lsAssert(array_sum($objects)===0,'quarantine_programs_not_allowed');
    $directory=LS_ROOT.'/shared/legacy-drbike-20261130';
    lsAssert(realpath($directory)===$directory,'private_snapshot_directory_required');
    $claim=$directory.'/database-claim.json';
    $complete=$directory.'/import-complete.json';
    if(str_starts_with($action,'recovery-')) {
        lsAssert(is_file($directory.'/schema-complete.json') && is_file($directory.'/employee-media-complete.json'),'prepared_snapshot_required');
        $helper=__DIR__.'/snapshot-recovery-'.LS_RECOVERY_HELPER.'.php';
        lsAssert(is_file($helper) && !is_link($helper) && hash_file('sha256',$helper)===LS_RECOVERY_HELPER,'recovery_helper_changed');
        require $helper;$stage=$action;
        echo json_encode(array_replace($report,lsRecovery($db,$profile,$input,$directory)),JSON_THROW_ON_ERROR).PHP_EOL;exit(0);
    }
    if($action==='identity-plan') {
        lsAssert(is_file($directory.'/schema-complete.json') && is_file($directory.'/employee-media-complete.json'),'prepared_snapshot_required');
        $stage=$action;echo json_encode(array_replace($report,lsIdentityPlan($db,$input,$directory)),JSON_THROW_ON_ERROR).PHP_EOL;exit(0);
    }
    if(in_array($action,['readiness','copy-employee-media'],true)) {
        lsAssert(is_file($directory.'/schema-complete.json') && !is_link($directory.'/schema-complete.json'),'completed_additional_schema_required');
        $quota=$input['account_free_bytes']??null;lsAssert($quota===null || is_int($quota) && $quota>=0,'invalid_account_quota');
        $streamed=($input['backup_storage_mode']??'')==='streamed-offsite';
        if($streamed) {
            $helper=__DIR__.'/snapshot-recovery-'.LS_RECOVERY_HELPER.'.php';
            lsAssert(is_file($helper) && !is_link($helper) && hash_file('sha256',$helper)===LS_RECOVERY_HELPER,'recovery_helper_changed');
            require $helper;lsRecoverySources($input);
            $proof=$input['offsite_proof']??[];
            $saved=json_decode(file_get_contents($directory.'/precutover-backup.json'),true,64,JSON_THROW_ON_ERROR);
            lsAssert(($proof['artifact_sha256']??null)===$saved['artifact_sha256'] && ($proof['artifact_bytes']??null)===$saved['artifact_bytes']
                && ($proof['all_entry_hashes_verified']??false)===true && ($proof['archive_authenticated']??false)===true
                && ($proof['database_connection_opened']??null)===false,'successful_offsite_verification_required');
        }
        $stage=$action;echo json_encode(array_replace($report,lsReadiness($db,$directory,$action==='copy-employee-media',$quota,$streamed)),JSON_THROW_ON_ERROR).PHP_EOL;exit(0);
    }
    if(str_starts_with($action,'schema-')) {
        lsAssert(is_file($claim) && !is_link($claim) && is_file($complete) && !is_link($complete),'completed_import_required');
        $saved=json_decode(file_get_contents($complete),true,64,JSON_THROW_ON_ERROR);
        lsAssert($saved['database']===LS_DATABASE && $saved['source_sha256']===$source
            && $saved['canonical_sha256']===$manifest['canonical_sha256'],'completed_snapshot_mismatch');
        $stage=$action;
        $result=lsSchema($db,$manifest,$input,$directory);
        echo json_encode(array_replace($report,$result,['read_only'=>$action!=='schema-apply']),JSON_THROW_ON_ERROR).PHP_EOL;exit(0);
    }
    if(in_array($action,['inspect','finalize'],true)) {
        lsAssert(is_file($claim) && !is_link($claim),'snapshot_claim_required');
        $saved=json_decode(file_get_contents($claim),true,64,JSON_THROW_ON_ERROR);
        lsAssert($saved['database']===LS_DATABASE && $saved['source_sha256']===$source
            && $saved['canonical_sha256']===$manifest['canonical_sha256'],'claimed_snapshot_mismatch');
        $stage='inspect_imported'; $counts=lsCounts($db,$manifest);
        $report+=['source_sha256'=>$source,'all_table_counts_verified'=>true,'exact_numeric_totals_verified'=>true,
            'schema_keys_verified'=>true,'canonical_sha256'=>$manifest['canonical_sha256'],
            'total_rows'=>array_sum($counts),'table_counts'=>$counts,'application_bound'=>false];
        if($action==='finalize') {
            foreach(['import-error.private','import-output.private'] as $name) {
                $file=$directory.'/'.$name;
                lsAssert(is_file($file) && !is_link($file) && filesize($file)===0,'clean_import_process_receipt_required');
            }
            lsSave($complete,$report+['import_completed_at'=>gmdate(DATE_ATOM),'legacy_jobs_executed'=>false]);
        }
        echo json_encode($report,JSON_THROW_ON_ERROR).PHP_EOL; exit(0);
    }
    if($action==='verify' || is_file($complete)) {
        lsAssert(is_file($claim) && !is_link($claim) && is_file($complete) && !is_link($complete),'completed_import_required');
        $saved=json_decode(file_get_contents($complete),true,64,JSON_THROW_ON_ERROR);
        lsAssert($saved['database']===LS_DATABASE && $saved['source_sha256']===$source
            && $saved['canonical_sha256']===$manifest['canonical_sha256'],'completed_snapshot_mismatch');
        $stage='verify_completed'; $counts=lsCounts($db,$manifest);
        $report+=['source_sha256'=>$source,'all_table_counts_verified'=>true,'exact_numeric_totals_verified'=>true,'total_rows'=>array_sum($counts),
            'table_counts'=>$counts,'replayed'=>true,'application_bound'=>false];
    } else {
        lsAssert($empty && !file_exists($claim),'empty_unclaimed_database_required');
        $stage='verify_archive'; $archive=$directory.'/validated.sql.gz';
        lsAssert(is_file($archive) && !is_link($archive) && filesize($archive)===$manifest['gzip_bytes']
            && hash_file('sha256',$archive)===$manifest['gzip_sha256'],'compressed_snapshot_mismatch');
        $stream=gzopen($archive,'rb'); lsAssert($stream!==false,'snapshot_unavailable');
        $digest=hash_init('sha256'); $bytes=0;
        while(!gzeof($stream)) { $chunk=gzread($stream,1048576); lsAssert($chunk!==false,'snapshot_read_failed');
            $bytes+=strlen($chunk); lsAssert($bytes<=$manifest['canonical_bytes'],'snapshot_size_changed'); hash_update($digest,$chunk); }
        gzclose($stream);
        lsAssert($bytes===$manifest['canonical_bytes'] && hash_final($digest)===$manifest['canonical_sha256'],'canonical_snapshot_mismatch');
        lsSave($claim,['schema'=>1,'purpose'=>'quarantined_legacy_snapshot','database'=>LS_DATABASE,
            'source_sha256'=>$source,'canonical_sha256'=>$manifest['canonical_sha256'],'application_bound'=>false,
            'claimed_at'=>gmdate(DATE_ATOM)]);
        lsAssert(is_executable('/usr/bin/mariadb'),'mariadb_client_required');
        $defaults=$directory.'/client.cnf';
        lsAssert(!file_exists($defaults) && !is_link($defaults),'new_client_file_required');
        $escape=fn(string $value)=>str_replace(['\\','"',"\n","\r"],['\\\\','\\"','\\n','\\r'],$value);
        $configuration="[client]\nhost=localhost\nuser=\"".LS_DATABASE."\"\npassword=\"".$escape($profile['password'])."\"\n";
        $handle=fopen($defaults,'x'); lsAssert($handle!==false,'client_configuration_unavailable');
        fwrite($handle,$configuration); fclose($handle); chmod($defaults,0600);
        $stage='import_process';
        try {
            $process=proc_open(['/usr/bin/mariadb','--defaults-file='.$defaults,'--binary-mode=1','--local-infile=0',
                '--skip-reconnect','--database='.LS_DATABASE],
                [0=>['pipe','r'],1=>['file',$directory.'/import-output.private','a'],2=>['file',$directory.'/import-error.private','a']],$pipes);
            lsAssert(is_resource($process),'import_process_unavailable');
            $stream=gzopen($archive,'rb');
            try {
                while(!gzeof($stream)) {
                    $chunk=gzread($stream,1048576); lsAssert($chunk!==false,'snapshot_read_failed');
                    $offset=0;
                    while($offset<strlen($chunk)) {
                        $written=@fwrite($pipes[0],substr($chunk,$offset));
                        lsAssert(is_int($written) && $written>0,'import_stream_failed'); $offset+=$written;
                    }
                }
            } finally { gzclose($stream); fclose($pipes[0]); }
            lsAssert(proc_close($process)===0,'snapshot_import_failed');
        } finally { unlink($defaults); }
        // The streaming import can outlast the server's idle timeout. Use a
        // fresh connection for verification instead of the pre-import session.
        $db=lsConnect($profile);
        $stage='verify_imported'; $counts=lsCounts($db,$manifest);
        $report=array_replace($report,['empty'=>false,'table_count'=>count($counts),'source_sha256'=>$source,
            'canonical_sha256'=>$manifest['canonical_sha256'],'all_table_counts_verified'=>true,'exact_numeric_totals_verified'=>true,
            'total_rows'=>array_sum($counts),'table_counts'=>$counts,'application_bound'=>false,
            'import_completed_at'=>gmdate(DATE_ATOM),'legacy_jobs_executed'=>false]);
        lsSave($complete,$report);
    }
    echo json_encode($report,JSON_THROW_ON_ERROR).PHP_EOL; exit(0);
} catch (Throwable $error) {
    $reason = $error instanceof PDOException ? 'database_connection_or_query_failed' : $error->getMessage();
    // No SQL messages, credentials, grants, data rows, or stack traces in output.
    echo json_encode(['error'=>'legacy_snapshot_rejected','reason'=>$reason,'stage'=>$stage,
        'sqlstate'=>$error instanceof PDOException?(string)$error->getCode():null,
        'vendor_code'=>$error instanceof PDOException?($error->errorInfo[1]??null):null,
        'verification_table'=>$GLOBALS['lsVerificationTable']??null], JSON_THROW_ON_ERROR).PHP_EOL;
    exit(3);
}
