<?php
declare(strict_types=1);

// Included only by its content hash from the named-quarantine operator.
function lsRecoveryState(PDO $db): array {
    $state=[];
    foreach($db->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as [$table,$kind]) {
        lsAssert($kind==='BASE TABLE' && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D',$table)===1,'base_tables_required');
        $checksum=$db->query('CHECKSUM TABLE `'.$table.'` EXTENDED')->fetch(PDO::FETCH_NUM)[1];
        lsAssert($checksum!==null,'table_checksum_required');
        $state[$table]=['rows'=>(int)$db->query('SELECT COUNT(*) FROM `'.$table.'`')->fetchColumn(),
            'checksum'=>(string)$checksum,'schema_sha256'=>hash('sha256',$db->query('SHOW CREATE TABLE `'.$table.'`')->fetch(PDO::FETCH_NUM)[1])];
    }
    ksort($state);return $state;
}
function lsRecoveryZip(ZipArchive $zip, array $manifest, ?string $extract=null): void {
    $entries=['database.sql'=>['bytes'=>$manifest['database_bytes'],'sha256'=>$manifest['database_sha256']]];
    foreach($manifest['files'] as $name=>$metadata) {
        lsAssert(str_starts_with($name,'employee-media/') && !str_contains($name,'..')
            && !str_contains($name,'\\') && !str_contains($name,"\0"),'private_archive_name_required');
        $entries['files/'.$name]=$metadata;
    }
    lsAssert($zip->numFiles===count($entries)+1,'backup_entry_set_mismatch');
    foreach($entries as $name=>$metadata) {
        $stat=$zip->statName($name);
        lsAssert($stat!==false && $stat['size']===$metadata['bytes'],'backup_entry_size_changed');
        $stream=$zip->getStream($name);lsAssert(is_resource($stream),'backup_entry_unavailable');
        $digest=hash_init('sha256');$size=0;$target=null;
        if($extract!==null) {
            $path=$extract.'/'.$name;
            if(!is_dir(dirname($path)))lsAssert(mkdir(dirname($path),0700,true),'rehearsal_directory_failed');
            lsAssert(!is_link(dirname($path)) && str_replace('\\','/',(string)realpath(dirname($path)))
                ===str_replace('\\','/',dirname($path)),'rehearsal_directory_scope');
            $target=fopen($path,'x');lsAssert(is_resource($target),'new_rehearsal_file_required');chmod($path,0600);
        }
        try {
            while(!feof($stream)) {
                $chunk=fread($stream,1048576);lsAssert($chunk!==false,'backup_entry_read_failed');
                $size+=strlen($chunk);lsAssert($size<=$metadata['bytes'],'backup_entry_size_changed');hash_update($digest,$chunk);
                if($target!==null)lsAssert(fwrite($target,$chunk)===strlen($chunk),'rehearsal_file_write_failed');
            }
        } finally {fclose($stream);if($target!==null)fclose($target);}
        lsAssert($size===$metadata['bytes'] && hash_final($digest)===$metadata['sha256'],'backup_entry_checksum_changed');
    }
}
function lsRecoverySources(array $input): string {
    $release=$input['release']['private_release']??'';
    lsAssert(preg_match('~^'.preg_quote(LS_ROOT,'~').'/releases/[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}-[a-f0-9]{8}$~D',$release)===1
        && realpath($release)===$release,'claimed_release_required');
    lsAssert(json_decode(file_get_contents($release.'/staging-release.json'),true,64,JSON_THROW_ON_ERROR)===$input['release'],'release_manifest_mismatch');
    $active=json_decode(file_get_contents(LS_ROOT.'/shared/active-release.json'),true,16,JSON_THROW_ON_ERROR);
    lsAssert(($active['release']??'')===basename($release),'active_release_changed');
    $sources=['app/Tenancy/Operations/MysqlSnapshot.php','app/Tenancy/Operations/BackupCipher.php',
        'app/Tenancy/Operations/StreamingBackupArchive.php'];
    lsAssert(array_keys($input['recovery_sources']??[])===$sources,'recovery_source_scope');
    foreach($sources as $source)lsAssert(is_file($release.'/'.$source) && !is_link($release.'/'.$source)
        && hash_file('sha256',$release.'/'.$source)===$input['recovery_sources'][$source],'recovery_source_changed');
    require_once $release.'/vendor/autoload.php';
    lsAssert(class_exists(ZipStream\ZipStream::class) && class_exists(GuzzleHttp\Psr7\FnStream::class),'streaming_backup_dependencies_required');
    return $release;
}
function lsStreamedMediaBackup(PDO $db, array $profile, array $input, string $directory,
    App\Tenancy\Operations\MysqlSnapshot $snapshot, array $connection): array {
    $artifact=$directory.'/full-media-backup.rtb';$receipt=$directory.'/full-media-backup.json';
    $mediaPath=$directory.'/employee-media-complete.json';
    lsAssert(is_file($mediaPath) && !is_link($mediaPath),'prepared_media_receipt_required');
    $files=json_decode(file_get_contents($mediaPath),true,64,JSON_THROW_ON_ERROR);
    $mediaHash=hash_file('sha256',$mediaPath);$bytes=array_sum(array_column($files,'bytes'));
    lsAssert(count($files)===2853 && $bytes===9136792130,'complete_audited_employee_media_required');
    if(!is_file($receipt)) {
        lsAssert(!file_exists($artifact),'unregistered_full_backup_requires_review');
        $required=(int)ceil($bytes*1.02)+150*1024*1024+2*1024*1024*1024;
        lsAssert(is_int($input['account_free_bytes']??null) && $input['account_free_bytes']>=$required,
            'verified_account_quota_headroom_required');
        $workspace=$directory.'/full-media-export';
        lsAssert(!file_exists($workspace) && mkdir($workspace,0700),'new_full_media_workspace_required');
        $before=lsRecoveryState($db);lsCounts($db,$input['snapshot'],true);
        try {$sql=$snapshot->export($connection,$workspace);}finally{if(is_file($workspace.'/client.cnf'))unlink($workspace.'/client.cnf');}
        lsAssert(filesize($sql)<=150*1024*1024,'review_sql_backup_budget');
        $db=lsConnect($profile);lsAssert(lsRecoveryState($db)===$before,'database_changed_during_backup');
        $manifest=['format'=>1,'store_id'=>'11111111-1111-4111-8111-111111111111','backup_id'=>$input['backup_id'],
            'purpose'=>'unbound_employee_migration_rehearsal','database_sha256'=>hash_file('sha256',$sql),'database_bytes'=>filesize($sql),
            'table_counts'=>array_map(fn($table)=>$table['rows'],$before),'table_checksums'=>array_map(fn($table)=>$table['checksum'],$before),
            'migrations'=>$db->query('SELECT migration FROM migrations ORDER BY migration')->fetchAll(PDO::FETCH_COLUMN),'files'=>[]];
        foreach($files as $name=>$metadata) {
            lsAssert(!str_contains($name,'..') && !str_contains($name,'\\') && !str_contains($name,':')
                && !str_starts_with($name,'/') && !str_contains($name,"\0"),'prepared_media_path_scope');
            $manifest['files']['employee-media/'.$name]=$metadata;
        }
        $archive=(new App\Tenancy\Operations\StreamingBackupArchive)->create($artifact,$manifest,$sql,
            fn(string $name)=>$directory.'/files/'.$name);
        lsAssert(hash_file('sha256',$mediaPath)===$mediaHash && lsRecoveryState(lsConnect($profile))===$before,
            'snapshot_changed_during_full_backup');
        $saved=['database'=>LS_DATABASE,'source_sha256'=>$input['snapshot']['source_sha256'],'media_receipt_sha256'=>$mediaHash,
            'artifact_sha256'=>hash_file('sha256',$artifact),'artifact_bytes'=>filesize($artifact),
            'manifest'=>$manifest,'state'=>$before,'created_at'=>gmdate(DATE_ATOM)]+$archive;
        lsSave($receipt,$saved);
    }
    lsAssert(is_file($artifact) && !is_link($artifact) && !is_link($receipt),'regular_full_backup_required');
    $saved=json_decode(file_get_contents($receipt),true,64,JSON_THROW_ON_ERROR);
    lsAssert($saved['database']===LS_DATABASE && $saved['source_sha256']===$input['snapshot']['source_sha256']
        && $saved['media_receipt_sha256']===$mediaHash && $saved['artifact_bytes']===filesize($artifact)
        && $saved['artifact_sha256']===hash_file('sha256',$artifact),'full_media_backup_changed');
    return ['database'=>LS_DATABASE,'artifact_sha256'=>$saved['artifact_sha256'],'artifact_bytes'=>$saved['artifact_bytes'],
        'archive_sha256'=>$saved['archive_sha256'],'archive_bytes'=>$saved['archive_bytes'],
        'file_count'=>count($saved['manifest']['files']),'table_count'=>count($saved['state']),
        'streamed_inputs_verified'=>true,'offsite_verification_required'=>true,'restore_executed'=>false,
        'application_bound'=>false,'original_database_used'=>false];
}
function lsRecovery(PDO $db, array $profile, array $input, string $directory): array {
    $release=lsRecoverySources($input);
    $env=Dotenv\Dotenv::parse(file_get_contents($release.'/.env'));
    lsAssert(($env['APP_ENV']??'')==='staging' && ($env['PLATFORM_MODE']??'')==='platform'
        && ($env['PLATFORM_DB_HOST']??'')==='localhost' && ($env['PLATFORM_DB_DATABASE']??'')==='u227071417_rp_central'
        && ($env['PLATFORM_DB_USERNAME']??'')==='u227071417_rp_central','central_staging_scope');
    $central=new PDO('mysql:host=localhost;dbname=u227071417_rp_central;charset=utf8mb4',
        'u227071417_rp_central',$env['PLATFORM_DB_PASSWORD'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $claim=json_decode(file_get_contents(LS_ROOT.'/shared/database-claim.json'),true,32,JSON_THROW_ON_ERROR);
    $marker=$central->query('SELECT resource_uuid FROM _retail_platform_identity')->fetchAll(PDO::FETCH_COLUMN);
    lsAssert(count($marker)===1 && $marker[0]===$claim['databases']['central']['resource_uuid'],'central_identity_mismatch');
    $query=$central->prepare('SELECT COUNT(*) FROM stores WHERE database_name=?');$query->execute([LS_DATABASE]);
    lsAssert((int)$query->fetchColumn()===0,'restore_requires_unbound_quarantine');
    $key=base64_decode($env['TENANT_BACKUP_KEY']??'',true);
    lsAssert(is_string($key) && strlen($key)===32 && hash('sha256',$key)===($input['backup_key_sha256']??''),'protected_backup_key_mismatch');
    $container=new Illuminate\Container\Container;Illuminate\Container\Container::setInstance($container);
    $container->instance('config',new Illuminate\Config\Repository(['tenant_operations'=>[
        'backup_key'=>$env['TENANT_BACKUP_KEY'],'max_archive_bytes'=>10*1024*1024*1024,'dump_flavor'=>'mariadb',
        'dump_binary'=>'/usr/bin/mariadb-dump','mysql_binary'=>'/usr/bin/mariadb','process_timeout'=>1800]]));
    $cipher=new App\Tenancy\Operations\BackupCipher;$snapshot=new App\Tenancy\Operations\MysqlSnapshot;
    $connection=['host'=>'localhost','port'=>3306,'database'=>LS_DATABASE,'username'=>LS_DATABASE,'password'=>$profile['password']];
    if($input['action']==='recovery-media-backup')return lsStreamedMediaBackup($db,$profile,$input,$directory,$snapshot,$connection);
    $artifact=$directory.'/precutover-backup.rtb';$receipt=$directory.'/precutover-backup.json';
    if(!is_file($receipt)) {
        lsAssert($input['action']==='recovery-backup' && !file_exists($artifact),'completed_quarantine_backup_required');
        $files=json_decode(file_get_contents($directory.'/employee-media-complete.json'),true,64,JSON_THROW_ON_ERROR);
        lsAssert(disk_free_space($directory)>4*(array_sum(array_column($files,'bytes'))+150*1024*1024),'recovery_disk_space_required');
        $workspace=$directory.'/recovery-export';lsAssert(!file_exists($workspace) && mkdir($workspace,0700),'new_recovery_workspace_required');
        $before=lsRecoveryState($db);
        lsCounts($db,$input['snapshot'],true);
        try {$sql=$snapshot->export($connection,$workspace);}finally{if(is_file($workspace.'/client.cnf'))unlink($workspace.'/client.cnf');}
        $db=lsConnect($profile);lsAssert(lsRecoveryState($db)===$before,'database_changed_during_backup');
        $manifest=['format'=>1,'store_id'=>'11111111-1111-4111-8111-111111111111','backup_id'=>$input['backup_id'],
            'purpose'=>'unbound_employee_migration_rehearsal','database_sha256'=>hash_file('sha256',$sql),'database_bytes'=>filesize($sql),
            'table_counts'=>array_map(fn($table)=>$table['rows'],$before),'table_checksums'=>array_map(fn($table)=>$table['checksum'],$before),
            'migrations'=>$db->query('SELECT migration FROM migrations ORDER BY migration')->fetchAll(PDO::FETCH_COLUMN),'files'=>[]];
        $zip=new ZipArchive;lsAssert($zip->open($workspace.'/snapshot.zip',ZipArchive::CREATE|ZipArchive::EXCL)===true,'new_backup_zip_required');
        try {
            foreach($files as $name=>$metadata) {
                $path=$directory.'/files/employee-media/'.$name;
                lsAssert(is_file($path) && !is_link($path) && filesize($path)===$metadata['bytes'] && hash_file('sha256',$path)===$metadata['sha256'],'prepared_media_changed');
                $manifest['files']['employee-media/'.$name]=$metadata;
                lsAssert($zip->addFile($path,'files/employee-media/'.$name),'backup_file_add_failed');
                $zip->setCompressionName('files/employee-media/'.$name,ZipArchive::CM_STORE);
            }
            lsAssert($zip->addFile($sql,'database.sql') && $zip->addFromString('manifest.json',json_encode($manifest,JSON_THROW_ON_ERROR)),'backup_manifest_add_failed');
        } finally {lsAssert($zip->close(),'backup_zip_close_failed');}
        $cipher->encrypt($workspace.'/snapshot.zip',$artifact);
        $saved=['database'=>LS_DATABASE,'source_sha256'=>$input['snapshot']['source_sha256'],'artifact_sha256'=>hash_file('sha256',$artifact),
            'artifact_bytes'=>filesize($artifact),'manifest'=>$manifest,'state'=>$before,'created_at'=>gmdate(DATE_ATOM)];
        lsSave($receipt,$saved);
    }
    lsAssert(is_file($artifact) && !is_link($artifact) && is_file($receipt) && !is_link($receipt),'regular_backup_artifact_required');
    $saved=json_decode(file_get_contents($receipt),true,64,JSON_THROW_ON_ERROR);
    lsAssert($saved['database']===LS_DATABASE && $saved['source_sha256']===$input['snapshot']['source_sha256']
        && $saved['artifact_bytes']===filesize($artifact) && $saved['artifact_sha256']===hash_file('sha256',$artifact),'quarantine_backup_changed');
    $workspace=$directory.'/recovery-verify-'.bin2hex(random_bytes(8));lsAssert(mkdir($workspace,0700),'new_verify_workspace_required');
    $cipher->decrypt($artifact,$workspace.'/snapshot.zip');
    $zip=new ZipArchive;lsAssert($zip->open($workspace.'/snapshot.zip')===true,'verified_backup_zip_required');
    $restore=$input['action']==='recovery-restore';
    try {
        lsAssert(json_decode($zip->getFromName('manifest.json'),true,64,JSON_THROW_ON_ERROR)===$saved['manifest'],'backup_manifest_changed');
        if($restore) {
            lsAssert(($input['offsite_sha256']??'')===$saved['artifact_sha256'],'matching_local_ciphertext_copy_required');
            lsAssert(!file_exists($directory.'/recovery-restore-started.json'),'rehearsal_already_started_requires_review');
            lsAssert(lsRecoveryState(lsConnect($profile))===$saved['state'],'quarantine_changed_since_backup');
            // Extract and verify every file BEFORE issuing any restoration SQL.
            lsRecoveryZip($zip,$saved['manifest'],$workspace.'/restored');
            lsSave($directory.'/recovery-restore-started.json',['database'=>LS_DATABASE,'artifact_sha256'=>$saved['artifact_sha256'],'started_at'=>gmdate(DATE_ATOM)]);
            try {$snapshot->restore($connection,$workspace.'/restored');}finally{if(is_file($workspace.'/restored/client.cnf'))unlink($workspace.'/restored/client.cnf');}
            lsAssert(lsRecoveryState(lsConnect($profile))===$saved['state'],'restored_database_checksum_mismatch');
            lsSave($directory.'/recovery-restore-complete.json',['database'=>LS_DATABASE,'artifact_sha256'=>$saved['artifact_sha256'],
                'table_count'=>count($saved['state']),'files_restored'=>count($saved['manifest']['files']),'completed_at'=>gmdate(DATE_ATOM)]);
        } else lsRecoveryZip($zip,$saved['manifest']);
    } finally {$zip->close();}
    // Only the disposable decrypted verification ZIP is removed. Keep the
    // encrypted artifact, SQL recovery source and extracted rehearsal files.
    unlink($workspace.'/snapshot.zip');
    return ['database'=>LS_DATABASE,'artifact_sha256'=>$saved['artifact_sha256'],'artifact_bytes'=>$saved['artifact_bytes'],
        'table_count'=>count($saved['state']),'file_count'=>count($saved['manifest']['files']),
        'archive_authenticated'=>true,'all_entry_hashes_verified'=>true,'restore_executed'=>$restore,
        'table_checksums_and_schema_verified'=>$restore,'application_bound'=>false,'original_database_used'=>false];
}
