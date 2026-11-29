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
    epAssert(in_array($input['action']??null,['preflight','migrate'],true),'action_scope');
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
    echo json_encode(['error'=>'employee_schema_failed','stage'=>$stage,'type'=>get_class($error),'reason'=>$reason,'backup'=>$directory??null,'status'=>$report['status']??[]]); exit(3);
}
