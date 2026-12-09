<?php
declare(strict_types=1);
$defaults = null;
try {
    if (PHP_SAPI !== 'cli' || ($envelope['payload']['operation'] ?? '') !== 'backup-current') throw new RuntimeException('explicit_sql6_backup_required');
    define('SQL6_CURRENT_LIBRARY_ONLY',true); eval(base64_decode($envelope['current_library'],true));
    extract(msOpenSql6Current($envelope['payload']),EXTR_SKIP);
    msAssert(($envelope['payload']['incoming_sha256'] ?? '') === 'a5eb4e6eb87062f162660da01ef3e0a3b07c3df25248823ab76e27d6736a3bdf','reviewed_sql6_source_required');
    msAssert(($profile['database'] ?? '') === 'u227071417_rp_drbike_next','sql6_backup_database_changed');
    $lockPath = MS_ROOT.'/shared/retail-runtime-push.lock'; msAssert(!is_link($lockPath),'sql6_backup_lock_linked');
    $runtimeLock = fopen($lockPath,'c'); msAssert($runtimeLock !== false && flock($runtimeLock,LOCK_EX|LOCK_NB),'sql6_backup_runtime_busy');
    msAssert((int)$db->selectOne('SELECT GET_LOCK(?,5) AS acquired',['retail-store:'.MS_STORE])->acquired === 1,'sql6_backup_store_busy');
    $directory = MS_ROOT.'/shared/sql6-current-backup-'.bin2hex(random_bytes(12));
    msAssert(realpath(MS_ROOT.'/shared') === MS_ROOT.'/shared' && mkdir($directory,0700),'sql6_backup_directory_failed');
    msAssert(realpath($directory) === $directory && disk_free_space($directory) > 512*1024*1024,'sql6_backup_space_required');
    $before = [];
    foreach ($tenant->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as [$table,$kind]) {
        msAssert($kind === 'BASE TABLE' && preg_match('/^[a-z_][a-z0-9_]*$/D',$table) === 1,'sql6_backup_table_invalid');
        $before[$table] = ['rows'=>(int)$tenant->query('SELECT COUNT(*) FROM `'.$table.'`')->fetchColumn(),
            'schema_sha256'=>hash('sha256',$tenant->query('SHOW CREATE TABLE `'.$table.'`')->fetch(PDO::FETCH_NUM)[1]),
            'checksum'=>(string)$tenant->query('CHECKSUM TABLE `'.$table.'` EXTENDED')->fetch(PDO::FETCH_NUM)[1]];
    }
    $defaults = $directory.'/client.cnf'; $handle = fopen($defaults,'x'); msAssert(is_resource($handle),'sql6_backup_client_failed'); chmod($defaults,0600);
    $escape = fn($v)=>str_replace(['\\','"',"\n","\r"],['\\\\','\\"','\\n','\\r'],(string)$v);
    $configuration = "[client]\nhost=localhost\nuser=u227071417_rp_drbike_next\npassword=\"".$escape($profile['password'])."\"\n";
    msAssert(fwrite($handle,$configuration) === strlen($configuration),'sql6_backup_client_failed'); fclose($handle);
    $binary = '/usr/bin/mariadb-dump'; msAssert(is_executable($binary),'sql6_backup_client_unavailable');
    $raw = $directory.'/database.sql';
    $process = proc_open([$binary,'--defaults-file='.$defaults,'--single-transaction','--skip-lock-tables','--skip-add-locks','--no-tablespaces','--hex-blob',
        '--skip-comments','--skip-dump-date','--skip-triggers','--routines=false','--events=false','u227071417_rp_drbike_next'],
        [0=>['file','/dev/null','r'],1=>['file',$raw,'x'],2=>['file',$directory.'/dump-error.private','x']],$pipes);
    msAssert(is_resource($process) && proc_close($process) === 0 && is_file($raw) && filesize($raw) > 0,'sql6_backup_dump_failed');
    unlink($defaults); $defaults = null;
    $digest = hash_file('sha256',$raw); $length = filesize($raw); $gzip = $directory.'/database.sql.gz';
    $incoming = fopen($raw,'rb'); $outgoing = gzopen($gzip,'wb6'); msAssert(is_resource($incoming) && is_resource($outgoing),'sql6_backup_compression_failed');
    while (!feof($incoming)) { $bytes = fread($incoming,1048576); msAssert(is_string($bytes) && gzwrite($outgoing,$bytes) === strlen($bytes),'sql6_backup_compression_failed'); }
    fclose($incoming); gzclose($outgoing); chmod($gzip,0600);
    $incoming = gzopen($gzip,'rb'); $hash = hash_init('sha256'); $read = 0;
    while (!gzeof($incoming)) { $bytes = gzread($incoming,1048576); msAssert(is_string($bytes),'sql6_backup_verification_failed'); $read += strlen($bytes); hash_update($hash,$bytes); }
    gzclose($incoming); msAssert($read === $length && hash_final($hash) === $digest,'sql6_backup_verification_failed');
    foreach ($before as $table=>$metadata) msAssert((int)$tenant->query('SELECT COUNT(*) FROM `'.$table.'`')->fetchColumn() === $metadata['rows']
        && hash('sha256',$tenant->query('SHOW CREATE TABLE `'.$table.'`')->fetch(PDO::FETCH_NUM)[1]) === $metadata['schema_sha256']
        && (string)$tenant->query('CHECKSUM TABLE `'.$table.'` EXTENDED')->fetch(PDO::FETCH_NUM)[1] === $metadata['checksum'],'sql6_backup_state_changed');
    $namespace = realpath($release.'/storage/app/tenant-files/tenants/'.MS_STORE);
    msAssert($namespace === MS_ROOT.'/shared/storage/app/tenant-files/tenants/'.MS_STORE || $namespace === $release.'/storage/app/tenant-files/tenants/'.MS_STORE,'sql6_backup_namespace_changed');
    $registry = $namespace.'/imported-media.json'; msAssert(is_file($registry) && !is_link($registry),'sql6_backup_registry_missing');
    $receipt = ['purpose'=>'same_database_sql6_refresh_backup','database'=>'u227071417_rp_drbike_next','store_id'=>MS_STORE,'created_at'=>gmdate(DATE_ATOM),
        'source_sha256'=>$envelope['payload']['incoming_sha256'],'raw_sha256'=>$digest,'raw_bytes'=>$length,'gzip_sha256'=>hash_file('sha256',$gzip),'gzip_bytes'=>filesize($gzip),
        'tables'=>$before,'claim'=>$claim,'store_raw'=>$store->getAttributes(),'media_registry'=>json_decode(file_get_contents($registry),true,128,JSON_THROW_ON_ERROR),
        'original_accessed'=>false,'database_writes'=>false,'restore_rehearsed'=>false];
    msAssert(file_put_contents($directory.'/backup-receipt.json',json_encode($receipt,JSON_THROW_ON_ERROR),LOCK_EX) !== false,'sql6_backup_receipt_failed'); chmod($directory.'/backup-receipt.json',0600);
    msAssert(!is_link($raw) && realpath($raw) === $raw && hash_file('sha256',$raw) === $digest && unlink($raw),'sql6_backup_raw_cleanup_failed');
    while (ob_get_level()) ob_end_clean();
    echo json_encode(['backup_directory'=>$directory,'database'=>'u227071417_rp_drbike_next','tables'=>count($before),'rows'=>array_sum(array_column($before,'rows')),
        'gzip_bytes'=>filesize($gzip),'decompression_verified'=>true,'restore_rehearsed'=>false,'database_writes'=>false,'original_accessed'=>false],JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    if (is_string($defaults) && is_file($defaults) && !is_link($defaults)) unlink($defaults);
    while (ob_get_level()) ob_end_clean();
    echo json_encode(['error'=>preg_match('/^[a-z][a-z0-9_]{0,89}$/D',$error->getMessage()) ? $error->getMessage() : 'sql6_backup_failed','type'=>get_class($error)],JSON_THROW_ON_ERROR).PHP_EOL; exit(3);
}
