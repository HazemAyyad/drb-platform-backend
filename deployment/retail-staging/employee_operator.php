<?php
declare(strict_types=1);

use App\Models\Platform\Store;
use App\Tenancy\Operations\TenantExecution;
use App\Tenancy\Operations\StoreOperationLock;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

ini_set('display_errors', '0');
ini_set('log_errors', '0');
umask(0077);
ob_start();
const EP_ROOT = '/home/u227071417/retail-platform-staging';
const EP_DATABASES = ['central' => 'u227071417_rp_central', 'doctor_bike_preview' => 'u227071417_rp_bike', 'altamayoz_preview' => 'u227071417_rp_tamayoz'];
const EP_STORES = ['doctor_bike_preview' => '11111111-1111-4111-8111-111111111111', 'altamayoz_preview' => '33333333-3333-4333-8333-333333333333'];
const EP_MIGRATIONS = [
    '2026_11_20_100000_create_inventory_web_portal' => ['tables' => ['inventory_count_sessions','inventory_location_balances','inventory_web_counts','inventory_web_documents','inventory_web_events','inventory_web_variant_states'], 'columns' => ['users.inventory_web_role','products.inventory_web_image']],
    '2026_11_28_000001_add_is_paused_to_employee_tasks' => ['tables' => [], 'columns' => ['employee_tasks.is_paused','employee_task_templates.is_paused','employee_task_occurrences.is_paused']],
    '2026_11_29_000001_create_employee_attendance_requests_table' => ['tables' => ['employee_attendance_requests'], 'columns' => []],
    '2026_11_29_000002_create_employee_operation_requests_table' => ['tables' => ['employee_operation_requests'], 'columns' => []],
    '2026_11_29_000003_create_employee_push_outbox_table' => ['tables' => ['employee_push_outbox'], 'columns' => []],
    '2026_11_29_000004_create_employee_identity_outbox_table' => ['tables' => ['employee_identity_outbox'], 'columns' => []],
];
function epAssert(bool $condition, string $code): void { if (!$condition) throw new RuntimeException($code); }
function epJson(string $path): array {
    epAssert(is_file($path) && !is_link($path), 'regular_private_file_required');
    return json_decode(file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
}
function epSave(string $path, string $data): void {
    $file = fopen($path, 'x'); epAssert($file !== false, 'new_backup_required');
    epAssert(fwrite($file,$data)===strlen($data), 'backup_write_failed'); fclose($file); chmod($path,0600);
}
function epDumpClient(): ?array {
    foreach([['flavor'=>'mariadb','dump'=>'/usr/bin/mariadb-dump','client'=>'/usr/bin/mariadb'],
        ['flavor'=>'mysql','dump'=>'/usr/bin/mysqldump','client'=>'/usr/bin/mysql']] as $candidate) {
        if(!is_file($candidate['dump']) || !is_executable($candidate['dump']) || !is_file($candidate['client']) || !is_executable($candidate['client'])) continue;
        $version=new Symfony\Component\Process\Process([$candidate['dump'],'--version']); $version->setTimeout(10);
        if($version->run()!==0) continue;
        $maria=str_contains(strtolower($version->getOutput()),'mariadb');
        if(($candidate['flavor']==='mariadb')!==$maria) continue;
        return $candidate;
    }
    return null;
}
function epBackupSources(array $input, string $release): void {
    $names=array_map(fn($name)=>'app/Tenancy/Operations/'.$name.'.php',
        ['TenantBackup','TenantOperations','MysqlSnapshot','BackupCipher','StreamingBackupArchive','TenantDatabaseAllocator','TenantFiles','StoreOperationLock','TenantExecution']);
    $names[]='config/tenant_operations.php';
    epAssert(array_keys($input['backup_sources']??[])===$names,'backup_source_scope');
    foreach($input['backup_sources'] as $name=>$digest) epAssert(is_file($release.'/'.$name) && !is_link($release.'/'.$name)
        && hash_file('sha256',$release.'/'.$name)===$digest,'backup_source_changed');
}
function epIdentity(PDO $db, array $claim, string $role): void {
    epAssert($db->query('SELECT DATABASE()')->fetchColumn() === EP_DATABASES[$role], 'database_scope_changed');
    $marker=$db->query('SELECT resource_uuid,store_uuid FROM _retail_platform_identity')->fetchAll(PDO::FETCH_ASSOC);
    epAssert(count($marker)===1 && $marker[0]['resource_uuid']===$claim['databases'][$role]['resource_uuid']
        && $marker[0]['store_uuid']===$claim['databases'][$role]['store_uuid'], 'database_identity_mismatch');
}
function epStatus(PDO $db, string $name, array $spec): string {
    $query=$db->prepare('SELECT COUNT(*) FROM migrations WHERE migration=?'); $query->execute([$name]);
    $logged=(int)$query->fetchColumn()===1;
    $found=[];
    foreach($spec['tables'] as $table) {
        $q=$db->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?'); $q->execute([$table]); $found[]=(int)$q->fetchColumn()===1;
    }
    foreach($spec['columns'] as $column) {
        [$table,$field]=explode('.',$column);
        $q=$db->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?'); $q->execute([$table,$field]); $found[]=(int)$q->fetchColumn()===1;
    }
    epAssert($logged ? !in_array(false,$found,true) : !in_array(true,$found,true), 'partial_or_unrecorded_schema_requires_review');
    return $logged ? 'applied' : 'pending';
}
function epBackup(PDO $db, array $claim, string $role, string $directory): array {
    epIdentity($db,$claim,$role);
    $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ'); $db->beginTransaction();
    try {
        $snapshot=['database'=>EP_DATABASES[$role],'identity'=>$claim['databases'][$role],'tables'=>[]];
        foreach($db->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as [$table,$kind]) {
            epAssert($kind==='BASE TABLE' && preg_match('/^[A-Za-z0-9_]+$/D',$table)===1,'unsupported_backup_object');
            $snapshot['tables'][$table]=['create'=>$db->query('SHOW CREATE TABLE `'.$table.'`')->fetch(PDO::FETCH_NUM)[1],
                'rows'=>$db->query('SELECT * FROM `'.$table.'`')->fetchAll(PDO::FETCH_ASSOC)];
        }
        $db->commit();
    } catch(Throwable $error) { if($db->inTransaction()) $db->rollBack(); throw $error; }
    $json=json_encode($snapshot,JSON_THROW_ON_ERROR); $gzip=gzencode($json,9); epAssert(is_string($gzip),'backup_compression_failed');
    $path=$directory.'/'.$role.'.json.gz'; epSave($path,$gzip);
    epAssert(hash_file('sha256',$path)===hash('sha256',$gzip) && gzdecode(file_get_contents($path))===$json,'backup_verification_failed');
    return ['file'=>basename($path),'sha256'=>hash('sha256',$gzip),'tables'=>count($snapshot['tables']),'bytes'=>strlen($gzip)];
}
$stage='input';
try {
    $input=json_decode(stream_get_contents(STDIN),true,64,JSON_THROW_ON_ERROR);
    epAssert(in_array($input['action']??null,['preflight','migrate','backup-preflight','configure-backup','backup','notification-preflight'],true),'action_scope');
    $release=$input['release']['private_release']??'';
    epAssert(preg_match('~^'.preg_quote(EP_ROOT,'~').'/releases/[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}-[a-f0-9]{8}$~D',$release)===1
        && realpath($release)===$release && realpath(EP_ROOT.'/shared')===EP_ROOT.'/shared','release_scope');
    epAssert(epJson(EP_ROOT.'/scope.json')===['schema'=>1,'domain'=>'retail-platform.dr-bike.shop','public_root'=>'/home/u227071417/domains/dr-bike.shop/public_html/retail-platform'],'scope_mismatch');
    epAssert(epJson($release.'/staging-release.json')===$input['release'],'manifest_mismatch');
    $active=epJson(EP_ROOT.'/shared/active-release.json');
    epAssert($active['domain']==='retail-platform.dr-bike.shop' && $active['release']===basename($release),'active_release_changed');
    epAssert(array_keys($input['migrations'])===array_keys(EP_MIGRATIONS),'migration_scope');
    foreach($input['migrations'] as $name=>$digest) {
        $path=$release.'/database/migrations/'.$name.'.php';
        epAssert(is_file($path) && !is_link($path) && hash_file('sha256',$path)===$digest,'migration_source_mismatch');
    }
    require $release.'/vendor/autoload.php';
    $env=Dotenv\Dotenv::parse(file_get_contents($release.'/.env'));
    epAssert(($env['APP_ENV']??null)==='staging' && ($env['PLATFORM_MODE']??null)==='platform'
        && ($env['APP_URL']??null)==='https://retail-platform.dr-bike.shop' && ($env['PLATFORM_DB_DATABASE']??null)===EP_DATABASES['central']
        && ($env['PLATFORM_DB_USERNAME']??null)===EP_DATABASES['central'] && ($env['PLATFORM_DB_HOST']??null)==='localhost'
        && ($env['DB_DATABASE']??null)==='retail_unscoped_forbidden' && ($env['DB_USERNAME']??null)==='' && ($env['DB_PASSWORD']??null)==='', 'isolated_configuration_required');
    $claim=epJson(EP_ROOT.'/shared/database-claim.json');
    epAssert($claim['domain']==='retail-platform.dr-bike.shop','claim_domain');
    $pdo=['central'=>new PDO('mysql:host=localhost;dbname='.EP_DATABASES['central'].';charset=utf8mb4',EP_DATABASES['central'],$env['PLATFORM_DB_PASSWORD'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION])];
    epIdentity($pdo['central'],$claim,'central');
    $cipher=new Illuminate\Encryption\Encrypter(base64_decode(substr($env['APP_KEY'],7)),'AES-256-CBC');
    $rows=$pdo['central']->query('SELECT id,database_name,connection_config FROM stores ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    epAssert(array_column($rows,'id')===array_values(EP_STORES),'store_scope');
    foreach(EP_STORES as $role=>$id) {
        $row=array_values(array_filter($rows,fn($s)=>$s['id']===$id))[0];
        $profile=json_decode($cipher->decryptString($row['connection_config']),true,32,JSON_THROW_ON_ERROR);
        epAssert($row['database_name']===EP_DATABASES[$role] && $profile['database']===EP_DATABASES[$role]
            && $profile['username']===EP_DATABASES[$role] && $profile['host']==='localhost' && (int)$profile['port']===3306,'tenant_profile_scope');
        $pdo[$role]=new PDO('mysql:host=localhost;dbname='.EP_DATABASES[$role].';charset=utf8mb4',$profile['username'],$profile['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        epIdentity($pdo[$role],$claim,$role);
    }
    $stage='schema_preflight'; $report=['action'=>$input['action'],'identity_verified'=>true,'databases'=>EP_DATABASES,'status'=>[]];
    foreach(EP_STORES as $role=>$id) foreach(EP_MIGRATIONS as $name=>$spec) $report['status'][$role][$name]=epStatus($pdo[$role],$name,$spec);
    if($input['action']==='notification-preflight') {
        $stage='notification_source_check';
        epAssert(count($input['notification_sources']??[])===24,'notification_source_set_required');
        foreach($input['notification_sources'] as $name=>$digest) {
            epAssert(preg_match('~^app/[A-Za-z0-9_/]+\.php$~D',$name)===1 && preg_match('/^[a-f0-9]{64}$/D',$digest)===1
                && is_file($release.'/'.$name) && !is_link($release.'/'.$name) && hash_file('sha256',$release.'/'.$name)===$digest,'notification_source_changed');
        }
        $app=require $release.'/bootstrap/app.php';$app->make(Kernel::class)->bootstrap();
        epAssert(config('platform.mode')==='platform' && config('database.connections.platform.database')===EP_DATABASES['central']
            && !config('platform_runtime.external_delivery_enabled'),'notification_bootstrap_scope');
        $guard=app(App\Tenancy\Runtime\NotificationRunGuard::class);
        epAssert($guard===app(App\Tenancy\Runtime\NotificationRunGuard::class),'notification_guard_not_shared');
        $report['notifications']=['source_files_verified'=>24,'audited_tasks'=>App\Tenancy\Runtime\ScheduledNotificationCommands::TASKS,
            'guard_shared'=>true,'tasks_executed'=>false,'external_delivery'=>false,'database_writes'=>false,'stores'=>[]];
        foreach(EP_STORES as $role=>$id) {
            $store=Store::findOrFail($id);
            $report['notifications']['stores'][$role]=app(App\Tenancy\Runtime\RuntimeScope::class)->run($store,function($connection) use($store,$claim,$role) {
                epIdentity($connection->getPdo(),$claim,$role);
                epAssert($connection->getSchemaBuilder()->hasTable('cron_job_logs'),'notification_journal_missing');
                $total=$connection->table('cron_job_logs')->count();
                $markers=$connection->table('cron_job_logs')->where('command_name','platform.runtime.notification-marker')->count();
                epAssert(App\Models\CronJobLog::count()===$total-$markers,'internal_receipts_visible');
                epAssert(App\Support\StoreTimezone::name()===$store->timezone,'notification_store_clock_changed');
                return ['identity_verified'=>true,'timezone'=>$store->timezone,'journal_ready'=>true,'internal_receipts_hidden'=>true];
            });
        }
        epAssert(!app(App\Tenancy\TenantContext::class)->active(),'notification_context_leaked');
    }
    if(in_array($input['action'],['backup-preflight','configure-backup','backup'],true)) {
        $stage='backup_capabilities';
        $resources=$pdo['central']->query('SELECT id,store_id,database_name FROM tenant_database_resources')->fetchAll(PDO::FETCH_ASSOC);
        $managed=[];
        foreach(EP_STORES as $role=>$id) {
            $matches=array_values(array_filter($resources,fn($resource)=>$resource['store_id']===$id && $resource['database_name']===EP_DATABASES[$role]));
            $managed[$role]=['resource_count'=>count($matches),'identity_matches'=>count($matches)===1 && $matches[0]['id']===$claim['databases'][$role]['resource_uuid']];
        }
        $binaries=[];
        foreach(['/usr/bin/mysqldump','/usr/bin/mariadb-dump','/usr/bin/mysql','/usr/bin/mariadb'] as $binary) $binaries[$binary]=is_file($binary) && is_executable($binary);
        $grants=$pdo['central']->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN);
        $globalAllocator=false;
        foreach($grants as $grant) {
            if(preg_match('~\bON\s+\*\.\*\s+TO\b~i',$grant) && (str_contains(strtoupper($grant),'CREATE USER') || str_contains(strtoupper($grant),'ALL PRIVILEGES'))) $globalAllocator=true;
        }
        $backupKey=base64_decode((string)($env['TENANT_BACKUP_KEY']??''),true);
        $report['backup']=['database_writes'=>false,'extensions'=>['zip'=>extension_loaded('zip'),'sodium'=>extension_loaded('sodium'),'pdo_mysql'=>extension_loaded('pdo_mysql')],
            'process_execution_available'=>function_exists('proc_open'),'binaries'=>$binaries,'managed_resources'=>$managed,
            'operations_enabled'=>($env['TENANT_OPERATIONS_ENABLED']??'false')==='true','backup_key_configured'=>is_string($backupKey) && strlen($backupKey)===32,
            'provisioner_configured'=>!empty($env['TENANT_PROVISIONER_USERNAME']) && !empty($env['TENANT_PROVISIONER_PASSWORD']),
            'central_account_has_global_allocator_privilege'=>$globalAllocator,'isolated_restore_database_claimed'=>false];
        $selectedClient=epDumpClient(); $report['backup']['selected_client']=$selectedClient;
    }
    if(in_array($input['action'],['configure-backup','backup'],true)) {
        $stage='backup_source_preflight'; epBackupSources($input,$release);
        epAssert(!is_file($release.'/bootstrap/cache/config.php'),'cached_configuration_requires_review');
        epAssert($selectedClient!==null && extension_loaded('zip') && extension_loaded('sodium'),'backup_capabilities_missing');
        foreach($managed as $metadata) epAssert($metadata['identity_matches'],'managed_resource_identity_required');
        if($input['action']==='configure-backup') {
            $stage='private_backup_configuration';
            $envPath=$release.'/.env';
            epAssert(is_file($envPath) && !is_link($envPath) && dirname(realpath($envPath))===$release,'private_environment_file_required');
            $before=file_get_contents($envPath);
            $current=Dotenv\Dotenv::parse($before);
            foreach(['APP_KEY','APP_ENV','APP_URL','PLATFORM_MODE','PLATFORM_DB_HOST','PLATFORM_DB_DATABASE','PLATFORM_DB_USERNAME','PLATFORM_DB_PASSWORD'] as $name)
                epAssert(($current[$name]??null)===($env[$name]??null),'environment_identity_changed');
            $encodedKey=(string)($current['TENANT_BACKUP_KEY']??'');
            if($encodedKey==='') $encodedKey=base64_encode(random_bytes(32));
            $rawKey=base64_decode($encodedKey,true);
            epAssert(is_string($rawKey) && strlen($rawKey)===32 && !hash_equals($rawKey,base64_decode(substr($current['APP_KEY'],7))), 'independent_backup_key_required');
            $settings=['TENANT_BACKUP_KEY'=>$encodedKey,'TENANT_OPERATIONS_ENABLED'=>'true','TENANT_DUMP_FLAVOR'=>$selectedClient['flavor'],
                'TENANT_MYSQLDUMP_BINARY'=>$selectedClient['dump'],'TENANT_MYSQL_BINARY'=>$selectedClient['client']];
            $next=$before;
            foreach($settings as $name=>$value) {
                $next=preg_replace('/^'.preg_quote($name,'/').'=.*\R?/m','',$next);
                $next.="\n".$name.'='.$value."\n";
            }
            $envBackup=EP_ROOT.'/shared/backup-env-before-'.bin2hex(random_bytes(12));
            epSave($envBackup,$before); epSave($envBackup.'-next',$next);
            epAssert(file_get_contents($envPath)===$before,'environment_changed_before_promotion');
            epAssert(rename($envBackup.'-next',$envPath),'backup_configuration_promotion_failed');
            $readback=Dotenv\Dotenv::parse(file_get_contents($envPath));
            foreach($settings as $name=>$value) epAssert(($readback[$name]??null)===$value,'backup_configuration_readback_failed');
            $report['configuration']=['operations_enabled'=>true,'dump_flavor'=>$selectedClient['flavor'],'private_env_backup'=>$envBackup,
                'backup_key_sha256'=>hash('sha256',$rawKey),'database_writes'=>false];
            $report['backup']['operations_enabled']=true; $report['backup']['backup_key_configured']=true;
            // Python removes this field before every report/log and protects it with Windows DPAPI.
            $report['_backup_key']=$encodedKey;
        } else {
            $stage='verified_local_key_required';
            epAssert(is_string($backupKey) && strlen($backupKey)===32 && hash_equals(hash('sha256',$backupKey),(string)($input['backup_key_sha256']??'')),'protected_local_backup_key_mismatch');
            epAssert(preg_match('/^[A-Za-z0-9_.:-]{1,100}$/D',(string)($input['request_key']??''))===1,'stable_backup_request_key_required');
            $app=require $release.'/bootstrap/app.php'; $app->make(Kernel::class)->bootstrap();
            epAssert(config('platform.mode')==='platform' && config('database.connections.platform.database')===EP_DATABASES['central']
                && config('tenant_operations.enabled') && config('tenant_operations.dump_flavor')===$selectedClient['flavor']
                && config('tenant_operations.dump_binary')===$selectedClient['dump'] && config('tenant_operations.mysql_binary')===$selectedClient['client'],'backup_bootstrap_scope');
            foreach(EP_STORES as $role=>$id) {
                $stage='encrypted_backup_'.$role;
                $store=Store::findOrFail($id);
                $operations=app(App\Tenancy\Operations\TenantOperations::class);
                $run=$operations->request('backup',$id,$input['request_key']);
                $report['runs'][$role]=['id'=>$run->id,'status'=>$run->status];
                $operations->execute($id,$run->id); $run->refresh();
                $verified=app(App\Tenancy\Operations\TenantBackup::class)->verify($run,$store);
                $report['runs'][$role]=['id'=>$run->id,'status'=>$run->status,'artifact_sha256'=>$run->artifact_sha256,
                    'artifact_bytes'=>(int)$run->artifact_bytes,'expires_at'=>$run->expires_at?->toIso8601String(),'verification'=>$verified];
                epAssert(Store::findOrFail($id)->status==='active','store_not_active_after_backup');
            }
            $report['source_database_writes']=false; $report['central_metadata_writes']=true; $report['restore_executed']=false;
        }
    }
    if($input['action']==='migrate') {
        $stage='backup'; $directory=EP_ROOT.'/shared/employee-migration-'.bin2hex(random_bytes(12));
        epAssert(mkdir($directory,0700),'backup_directory_failed'); $report['backup']=$directory;
        foreach($pdo as $role=>$db) $report['backups'][$role]=epBackup($db,$claim,$role,$directory);
        epSave($directory.'/preflight.json',json_encode($report,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
        $stage='bootstrap'; $app=require $release.'/bootstrap/app.php'; $app->make(Kernel::class)->bootstrap();
        epAssert(config('platform.mode')==='platform' && config('database.connections.platform.database')===EP_DATABASES['central'],'bootstrap_scope');
        $stage='schema_apply';
        foreach(EP_STORES as $role=>$id) {
            $store=Store::findOrFail($id);
                app(StoreOperationLock::class)->run($id,fn()=>app(TenantExecution::class)->run($store,function() use($role,$pdo,$claim,$release) {
                epIdentity(DB::connection()->getPdo(),$claim,$role);
                $batch=(int)DB::table('migrations')->max('batch')+1;
                foreach(EP_MIGRATIONS as $name=>$spec) {
                    if(epStatus($pdo[$role],$name,$spec)==='applied') continue;
                    (require $release.'/database/migrations/'.$name.'.php')->up();
                    DB::table('migrations')->insert(['migration'=>$name,'batch'=>$batch]);
                    epAssert(epStatus($pdo[$role],$name,$spec)==='applied','migration_after_check_failed');
                }
            }));
        }
        // Read again outside the callbacks; arrow closures capture report arrays by value.
        foreach(EP_STORES as $role=>$id) foreach(EP_MIGRATIONS as $name=>$spec) $report['status'][$role][$name]=epStatus($pdo[$role],$name,$spec);
        epSave($directory.'/applied.json',json_encode($report,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
    }
    ob_end_clean(); echo json_encode($report,JSON_THROW_ON_ERROR);
} catch(Throwable $error) {
    while(ob_get_level()) ob_end_clean();
    $reason=preg_match('/^[a-z_]{1,80}$/D',$error->getMessage()) ? $error->getMessage() : 'operator_failed';
    echo json_encode(['error'=>'employee_schema_failed','stage'=>$stage,'type'=>get_class($error),'reason'=>$reason,'backup'=>$directory??null,'status'=>$report['status']??[],'runs'=>$report['runs']??[]]); exit(3);
}
