<?php
declare(strict_types=1);

// CLI only. Binds the user's independent snapshot; never connects to the original.
ini_set('display_errors', '0'); ini_set('log_errors', '0'); umask(0077);
const BD_ROOT = '/home/u227071417/retail-platform-staging';
const BD_STORE = '11111111-1111-4111-8111-111111111111';
const BD_DATABASE = 'u227071417_rp_drbike_new';
const BD_IDENTITY_PLAN = '09e98ae0ce3a8390c9f2bdcf1d0aa40726a59f14106ea78c8407605764a0868d';
const BD_MEDIA_PLAN = '230a05d698d17529e5e3cc9a4341822e242839b8420d91cfd378600458f22669';
function bdAssert(bool $ok, string $code): void { if (!$ok) throw new RuntimeException($code); }
function bdJson(string $path): array {
    bdAssert(is_file($path) && !is_link($path), 'regular_private_file_required');
    return json_decode(file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
}
function bdUuid(): string {
    $h=bin2hex(random_bytes(16)); return substr($h,0,8).'-'.substr($h,8,4).'-4'.substr($h,13,3).'-a'.substr($h,17,3).'-'.substr($h,20);
}
function bdAtomic(string $path, string $data): void {
    bdAssert(!is_link($path), 'linked_destination');
    $tmp=$path.'.binding-'.bin2hex(random_bytes(8));
    $f=fopen($tmp,'x'); bdAssert($f!==false && fwrite($f,$data)===strlen($data),'atomic_write_failed');
    fflush($f); fclose($f); chmod($tmp,0600); bdAssert(rename($tmp,$path),'atomic_promotion_failed');
}
function bdRows(PDO $db,string $sql,array $args=[]): array { $s=$db->prepare($sql);$s->execute($args);return $s->fetchAll(PDO::FETCH_ASSOC); }
function bdSql(PDO $db,string $sql,array $args=[]): int { $s=$db->prepare($sql);$s->execute($args);return $s->rowCount(); }
function bdMarker(PDO $db,array $identity): void {
    bdAssert(bdRows($db,'SELECT resource_uuid,store_uuid FROM _retail_platform_identity')===[['resource_uuid'=>$identity['resource_uuid'],'store_uuid'=>$identity['store_uuid']]],'database_identity_changed');
}
function bdHttp(string $path,string $method='GET',?string $token=null,string $store=BD_STORE): array {
    bdAssert(str_starts_with($path,'/api/') && !str_contains($path,"\r") && !str_contains($path,"\n"),'http_probe_path_rejected');
    $curl=curl_init('https://retail-platform.dr-bike.shop'.$path);
    $headers=['Accept: application/json','lang: ar'];if($store!=='')$headers[]='X-Store-ID: '.$store;if($token!==null)$headers[]='Authorization: Bearer '.$token;
    $server=null;
    curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_TIMEOUT=>25,CURLOPT_HTTPHEADER=>$headers,
        CURLOPT_HEADERFUNCTION=>function($handle,$line)use(&$server){if(str_starts_with(strtolower($line),'server:'))$server=trim(substr($line,7));return strlen($line);}]);
    if($method==='POST') {curl_setopt($curl,CURLOPT_POST,true);curl_setopt($curl,CURLOPT_POSTFIELDS,'{}');$headers[]='Content-Type: application/json';curl_setopt($curl,CURLOPT_HTTPHEADER,$headers);}
    $body=curl_exec($curl);$status=(int)curl_getinfo($curl,CURLINFO_HTTP_CODE);curl_close($curl);
    bdAssert(is_string($body),'http_probe_transport_failed');return [$status,$body,['server'=>$server]];
}
function bdDimensions(array $source,array $served,int $orientation): bool {
    [$width,$height]=$source;if(in_array($orientation,[5,6,7,8],true))[$width,$height]=[$height,$width];
    [$w,$h]=$served;
    return $width>0 && $height>0 && $w>=min(32,$width) && $h>=min(32,$height) && $w<=$width && $h<=$height
        && abs(($w/$h)/($width/$height)-1)<0.005;
}
// __OWNER_FUNCTIONS__
// __DEMO_FUNCTIONS__
function bdReadChecks(PDO $central,array $members,array $users,array $registry,string $timezone,string $namespace): array {
    $minted=[];$checks=['account_identity'=>0,'public_bootstrap'=>0,'public_catalog'=>0,'imported_images'=>0,'cross_shop_denials'=>0];
    try {
        foreach($users as $user) {
            $member=array_values(array_filter($members,fn($m)=>(int)$m['tenant_user_id']===(int)$user['id']))[0];
            $row=bdRows($central,'SELECT id,auth_version FROM store_memberships WHERE platform_user_id=? AND store_id=?',[$member['platform_user_id'],BD_STORE])[0];
            $id=bdUuid();$secret=bin2hex(random_bytes(32));$token='rtp_'.$id.'.'.$secret;
            $expires=(new DateTimeImmutable('now',new DateTimeZone($timezone)))->modify('+5 minutes')->format('Y-m-d H:i:s');
            bdSql($central,'INSERT INTO platform_personal_access_tokens(id,platform_user_id,store_id,membership_id,membership_version,token_hash,expires_at,created_at,updated_at) VALUES (?,?,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())',[$id,$member['platform_user_id'],BD_STORE,$row['id'],$row['auth_version'],hash('sha256',$secret),$expires]);$minted[]=$id;
            [$status,$body]=bdHttp('/api/me','POST',$token);$payload=json_decode($body,true);
            $GLOBALS['bdProbe']=['check'=>'account_identity','ordinal'=>$checks['account_identity']+1,'http_status'=>$status,
                'body_status'=>is_string($payload['status']??null)?substr($payload['status'],0,30):null,
                'body_code'=>preg_match('/^[a-z_]{1,90}$/D',(string)($payload['code']??''))?$payload['code']:null];
            bdAssert($status===200 && ($payload['status']??'')==='success' && (int)($payload['user']['id']??0)===(int)$user['id'] && ($payload['user']['type']??'')===$user['type'],'account_identity_http_failed');$checks['account_identity']++;
            if($checks['cross_shop_denials']===0) { [$status]=bdHttp('/api/me','POST',$token,'33333333-3333-4333-8333-333333333333');bdAssert(in_array($status,[401,403,404],true),'cross_shop_http_failed');$checks['cross_shop_denials']++; }
        }
        foreach(['store-a'=>BD_STORE,'altamayoz'=>'33333333-3333-4333-8333-333333333333'] as $slug=>$store) foreach(['bootstrap','catalog'] as $endpoint) {
            [$status,$body]=bdHttp('/api/platform/public/stores/'.$slug.'/'.$endpoint,'GET',null,$store);$data=json_decode($body,true);
            bdAssert($status===200 && ($data['store']['id']??'')===$store,'storefront_http_failed');$checks['public_'.$endpoint]++;
        }
        $selected=[];$largest=null;$largestName=null;
        foreach($registry['files'] as $name=>$file)if(str_starts_with($file['path'],'public/imported/')) {
            if(str_ends_with($name,'.svg') && !isset($selected['svg']))$selected['svg']=[$name,$file];
            if(preg_match('/\.(png|jpe?g|webp|gif)$/D',$name) && ($largest===null || $file['bytes']>$largest['bytes'])) {$largest=$file;$largestName=$name;}
        }
        bdAssert($largest!==null,'imported_image_probe_missing');$selected['large']=[$largestName,$largest];
        foreach($selected as $kind=>[$name,$file]) {
            [$status,$body,$edge]=bdHttp('/api/platform/public/stores/store-a/media/imported/'.$name);
            $GLOBALS['bdProbe']=['check'=>'imported_image','kind'=>$kind,'http_status'=>$status,'expected_bytes'=>$file['bytes'],'received_bytes'=>strlen($body),'hash_matches'=>hash('sha256',$body)===$file['sha256']];
            $valid=$status===200 && strlen($body)===$file['bytes'] && hash('sha256',$body)===$file['sha256'];
            if($kind==='large') {
                $sourceSize=@getimagesize($namespace.'/'.$file['path']);$servedSize=@getimagesizefromstring($body);
                $GLOBALS['bdProbe']['source_dimensions']=$sourceSize?[$sourceSize[0],$sourceSize[1]]:null;
                $GLOBALS['bdProbe']['served_dimensions']=$servedSize?[$servedSize[0],$servedSize[1]]:null;
                $exif=function_exists('exif_read_data')?@exif_read_data($namespace.'/'.$file['path'],'IFD0',true):false;
                $orientation=(int)($exif['IFD0']['Orientation']??1);$GLOBALS['bdProbe']['orientation']=$orientation;$GLOBALS['bdProbe']['edge_server']=$edge['server'];
                if(!$valid && $status===200 && $sourceSize && $servedSize && $edge['server']==='hcdn'
                    && hash_file('sha256',$namespace.'/'.$file['path'])===$file['sha256']
                    && bdDimensions([$sourceSize[0],$sourceSize[1]],[$servedSize[0],$servedSize[1]],$orientation)) {
                    $valid=true;$checks['edge_optimized_image']=['source_bytes'=>$file['bytes'],'served_bytes'=>strlen($body),'orientation'=>$orientation,
                        'source_dimensions'=>[$sourceSize[0],$sourceSize[1]],'served_dimensions'=>[$servedSize[0],$servedSize[1]],'stored_original_hash_verified'=>true];
                }
            }
            bdAssert($valid,'imported_image_http_failed');$checks['imported_images']++;
            [$status]=bdHttp('/api/platform/public/stores/altamayoz/media/imported/'.$name,'GET',null,'33333333-3333-4333-8333-333333333333');
            bdAssert(in_array($status,[403,404],true),'imported_image_cross_shop_failed');$checks['cross_shop_denials']++;
        }
        return $checks+['disposable_tokens_removed'=>true,'business_mutations'=>false];
    } finally { foreach($minted as $id)bdSql($central,'DELETE FROM platform_personal_access_tokens WHERE id=?',[$id]); }
}
if (defined('BD_LIBRARY_ONLY')) return;
$central=null;$committed=false;$markerCreated=false;$moves=[];$claimBefore=null;$oldRunnerBefore=null;$oldRunnerPath=null;$claimPath=BD_ROOT.'/shared/database-claim.json';$backup=null;
try {
    bdAssert(PHP_SAPI==='cli','explicit_cli_required');
    $input=json_decode(stream_get_contents(STDIN),true,64,JSON_THROW_ON_ERROR);
    $action=$input['action']??''; bdAssert(in_array($action,['preview','apply','verify','owner-preview','owner-apply','diagnose-owner','demo-preview','demo-apply'],true),'binding_action_rejected');
    $library=$input['library']??'';
    bdAssert(preg_match('~^'.preg_quote(BD_ROOT,'~').'/shared/legacy-snapshot-([a-f0-9]{64})\.php$~D',$library,$match)===1
        && $match[1]===($input['library_sha256']??'') && !is_link($library) && hash_file('sha256',$library)===$match[1],'pinned_library_required');
    define('LS_LIBRARY_ONLY',true); require $library;
    $directory=BD_ROOT.'/shared/legacy-drbike-20261130';
    bdAssert(realpath($directory)===$directory && realpath(BD_ROOT.'/shared')===BD_ROOT.'/shared','private_scope_changed');
    bdAssert(bdJson(BD_ROOT.'/scope.json')===['schema'=>1,'domain'=>'retail-platform.dr-bike.shop','public_root'=>'/home/u227071417/domains/dr-bike.shop/public_html/retail-platform'],'domain_scope_changed');
    $release=$input['release']['private_release']??'';
    bdAssert(preg_match('~^'.preg_quote(BD_ROOT,'~').'/releases/[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}-[a-f0-9]{8}$~D',$release)===1 && realpath($release)===$release,'release_scope_changed');
    bdAssert(bdJson($release.'/staging-release.json')===$input['release'] && (bdJson(BD_ROOT.'/shared/active-release.json')['release']??'')===basename($release),'release_manifest_changed');
    foreach($input['media_sources'] as $source=>$digest) bdAssert(is_file($release.'/'.$source) && hash_file('sha256',$release.'/'.$source)===$digest,'deployed_media_contract_changed');
    require_once $release.'/vendor/autoload.php';
    $env=Dotenv\Dotenv::parse(file_get_contents($release.'/.env'));
    bdAssert(($env['APP_ENV']??'')==='staging' && ($env['PLATFORM_MODE']??'')==='platform'
        && ($env['PLATFORM_DB_HOST']??'')==='localhost' && ($env['PLATFORM_DB_DATABASE']??'')==='u227071417_rp_central'
        && ($env['PLATFORM_DB_USERNAME']??'')==='u227071417_rp_central' && ($env['DB_USERNAME']??'')==='' && ($env['DB_PASSWORD']??'')==='','isolated_environment_required');
    bdAssert(($input['database']['name']??'')===BD_DATABASE && ($input['database']['username']??'')===BD_DATABASE,'named_database_required');
    $tenant=lsConnect($input['database']);
    foreach($tenant->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN) as $grant) {
        $grant=str_replace(['\\_','\\%'],['_','%'],$grant);
        bdAssert(preg_match('~^GRANT USAGE ON \*\.\* TO ~i',$grant)===1 || preg_match('~ ON `'.BD_DATABASE.'`\.\* TO ~i',$grant)===1,'database_account_not_confined');
    }
    $GLOBALS['bdProbeCentralFactory']=static fn () => new PDO('mysql:host=localhost;dbname=u227071417_rp_central;charset=utf8mb4','u227071417_rp_central',$env['PLATFORM_DB_PASSWORD'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    $central=($GLOBALS['bdProbeCentralFactory'])();
    $claim=bdJson($claimPath); bdAssert(($claim['domain']??'')==='retail-platform.dr-bike.shop','claim_domain_changed'); bdMarker($central,$claim['databases']['central']);
    $cipher=new Illuminate\Encryption\Encrypter(base64_decode(substr($env['APP_KEY'],7)),'AES-256-CBC');
    $store=bdRows($central,'SELECT * FROM stores WHERE id=?',[BD_STORE])[0]??null; bdAssert($store!==null,'store_missing');
    $prepared=bdJson($directory.'/imported-media-prepared-'.$input['snapshot']['source_sha256'].'.json');
    bdAssert($prepared['media_plan_sha256']===BD_MEDIA_PLAN,'prepared_media_required');
    $identity=bdJson($directory.'/identity-plan-'.BD_IDENTITY_PLAN.'.json');
    bdAssert(hash('sha256',json_encode($identity,JSON_THROW_ON_ERROR))===BD_IDENTITY_PLAN && $identity['selected_owners']===['hazem'=>[12],'mahmoud'=>[70]] && count($identity['identities'])===9,'reviewed_identity_plan_required');
    $users=[];
    foreach($identity['identities'] as $entry) {
        $user=bdRows($tenant,'SELECT id,name,email,password,type,is_blocked,deleted_at FROM users WHERE id=?',[$entry['tenant_user_id']])[0]??null;
        bdAssert($user!==null && !$user['is_blocked'] && $user['deleted_at']===null && $user['type']===$entry['type']
            && hash_equals($entry['local_credential_fingerprint'],hash('sha256',strtolower(trim($user['email'])).'|'.$user['password'])),'source_credentials_changed');
        if($user['type']==='employee') bdAssert(count(bdRows($tenant,'SELECT id FROM employee_details WHERE user_id=? AND is_suspended=0 AND deleted_at IS NULL',[$user['id']]))===1,'employee_not_eligible');
        $user['role']=in_array((int)$user['id'],[12,70],true)?'owner':($user['type']==='admin'?'manager':'employee'); $users[]=$user;
    }
    $filesRoot=realpath($release.'/storage/app/tenant-files');
    bdAssert(in_array($filesRoot,[$release.'/storage/app/tenant-files',BD_ROOT.'/shared/storage/app/tenant-files'],true) && !is_link($release.'/storage/app/tenant-files'),'tenant_files_root_changed');
    $namespace=$filesRoot.'/tenants/'.BD_STORE; bdAssert(realpath($namespace)===$namespace && !is_link($namespace),'tenant_namespace_changed');
    $oldRunnerPath=BD_ROOT.'/shared/retail-runtime-push-'.$input['old_runner_sha256'].'.php';
    $runner=$input['runner']??'';
    bdAssert($runner===BD_ROOT.'/shared/retail-runtime-push-'.$input['runner_sha256'].'.php' && !is_link($runner) && hash_file('sha256',$runner)===$input['runner_sha256'],'runner_source_changed');
    bdAssert(hash('sha256',$input['forwarder'])===$input['forwarder_sha256'],'forwarder_source_changed');
    $donePath=$directory.'/binding-completed.json';
    if(in_array($action,['verify','owner-preview','owner-apply','diagnose-owner','demo-preview','demo-apply'],true)) {
        $done=bdJson($donePath); bdAssert($store['database_name']===BD_DATABASE,'application_not_bound');
        $profile=json_decode($cipher->decryptString($store['connection_config']),true,32,JSON_THROW_ON_ERROR);
        bdAssert($profile['database']===BD_DATABASE && $profile['username']===BD_DATABASE && hash_equals($profile['password'],$input['database']['password']),'bound_profile_changed');
        bdAssert($claim['databases']['doctor_bike_preview']['database']===BD_DATABASE,'new_database_claim_missing'); bdMarker($tenant,$claim['databases']['doctor_bike_preview']);
        $resource=bdRows($central,'SELECT database_name,store_id,connection_config FROM tenant_database_resources WHERE id=?',[$claim['databases']['doctor_bike_preview']['resource_uuid']]);
        bdAssert(count($resource)===1 && $resource[0]['database_name']===BD_DATABASE && $resource[0]['store_id']===BD_STORE && $cipher->decryptString($resource[0]['connection_config'])===$cipher->decryptString($store['connection_config']),'managed_resource_missing');
        $members=bdRows($central,"SELECT platform_user_id,tenant_user_id,role FROM store_memberships WHERE store_id=? AND status='active' ORDER BY tenant_user_id",[BD_STORE]);
        bdAssert(count($members)===9,'membership_count_changed');
        foreach($users as $user) {
            $matches=array_values(array_filter($members,fn($m)=>(int)$m['tenant_user_id']===(int)$user['id']));
            bdAssert(count($matches)===1 && $matches[0]['role']===$user['role'],'membership_role_changed');
            $account=bdRows($central,'SELECT email,password,is_super_admin,status FROM platform_users WHERE id=?',[$matches[0]['platform_user_id']])[0];
            bdAssert($account['status']==='active' && !$account['is_super_admin'] && strtolower($account['email'])===strtolower(trim($user['email'])) && hash_equals($account['password'],$user['password']),'central_credentials_changed');
        }
        bdAssert(hash_file('sha256',$oldRunnerPath)===$input['forwarder_sha256'] && is_file($namespace.'/imported-media.json') && is_dir($namespace.'/employee-media') && is_dir($namespace.'/public/imported'),'bound_files_or_runner_missing');
        if(in_array($action,['demo-preview','demo-apply'],true)) { echo json_encode(bdDemo($central,$tenant,$cipher,$claim,$input,$directory,$filesRoot),JSON_THROW_ON_ERROR).PHP_EOL;exit; }
        if($action!=='verify') { $tenant=null;echo json_encode(bdOwnerAccess($central,$cipher,$claim,$input,$directory,$env['APP_TIMEZONE']??'Asia/Hebron'),JSON_THROW_ON_ERROR).PHP_EOL;exit; }
        $report=['application_bound'=>true,'database'=>BD_DATABASE,'active_accounts'=>9,'owners'=>2,'managers'=>1,'employees'=>6,'password_hashes_preserved'=>true,'original_changed'=>false,'database_writes'=>false];
        if($input['http_checks']??false) { $tenant=null;$report['http_checks']=bdReadChecks($central,$members,$users,bdJson($namespace.'/imported-media.json'),$env['APP_TIMEZONE']??'Asia/Hebron',$namespace);$report['database_writes']=true;$report['write_scope']='disposable_auth_metadata_only'; }
        echo json_encode($report,JSON_THROW_ON_ERROR).PHP_EOL; exit;
    }
    bdAssert(!is_file($donePath) && $store['database_name']==='u227071417_rp_bike' && hash('sha256',$store['connection_config'])===$identity['store_profile_fingerprint'],'current_store_profile_changed');
    bdAssert(($claim['databases']['doctor_bike_preview']['database']??'')==='u227071417_rp_bike','old_database_claim_changed');
    $oldProfile=json_decode($cipher->decryptString($store['connection_config']),true,32,JSON_THROW_ON_ERROR);
    bdAssert($oldProfile['database']==='u227071417_rp_bike' && $oldProfile['username']==='u227071417_rp_bike' && $oldProfile['host']==='localhost','old_profile_scope_changed');
    $oldDb=new PDO('mysql:host=localhost;dbname=u227071417_rp_bike;charset=utf8mb4',$oldProfile['username'],$oldProfile['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]); bdMarker($oldDb,$claim['databases']['doctor_bike_preview']);
    bdAssert(bdRows($tenant,"SHOW TABLES LIKE '_retail_platform_identity'")===[],'unbound_snapshot_required');
    lsCounts($tenant,$input['snapshot'],true);
    $media=bdJson($directory.'/files/imported-media.json'); bdAssert(count($media['files'])===2512 && $media['store_id']===BD_STORE,'prepared_media_registry_changed');
    foreach($media['files'] as $file) bdAssert(!is_link($directory.'/files/'.$file['path']) && is_file($directory.'/files/'.$file['path']) && filesize($directory.'/files/'.$file['path'])===$file['bytes'],'prepared_asset_missing');
    $employee=bdJson($directory.'/employee-media-complete.json');
    bdAssert(count($employee)===2853,'complete_employee_media_required');
    foreach($employee as $relative=>$file) bdAssert(is_file($directory.'/files/employee-media/'.$relative) && !is_link($directory.'/files/employee-media/'.$relative) && filesize($directory.'/files/employee-media/'.$relative)===$file['bytes'],'employee_asset_missing');
    bdAssert(!file_exists($namespace.'/public/imported') && !is_link($namespace.'/public/imported') && !file_exists($namespace.'/imported-media.json'),'namespace_imported_collision');
    bdAssert(!is_link($namespace.'/employee-media') && hash_file('sha256',$oldRunnerPath)===$input['old_runner_sha256'],'existing_runner_or_media_changed');
    $members=bdRows($central,'SELECT id,platform_user_id,tenant_user_id,role,status,auth_version FROM store_memberships WHERE store_id=? ORDER BY id',[BD_STORE]);
    bdAssert($members===$identity['current_memberships'],'qa_memberships_changed');
    foreach($users as $user) bdAssert(bdRows($central,'SELECT id FROM platform_users WHERE LOWER(email)=?',[strtolower(trim($user['email']))])===[],'central_identity_conflict');
    bdAssert(bdRows($central,"SELECT id FROM platform_task_runs WHERE store_id=? AND status='running'",[BD_STORE])===[],'store_runtime_busy');
    bdAssert(bdRows($central,"SELECT id FROM tenant_operation_runs WHERE store_id=? AND status IN ('queued','running')",[BD_STORE])===[],'store_operation_pending');
    bdAssert(bdRows($central,'SELECT id FROM tenant_database_resources WHERE database_name=?',[BD_DATABASE])===[],'new_resource_already_registered');
    $plan=['format'=>1,'source_sha256'=>$input['snapshot']['source_sha256'],'database'=>BD_DATABASE,'store_id'=>BD_STORE,'store_profile_fingerprint'=>$identity['store_profile_fingerprint'],
        'identity_plan_sha256'=>BD_IDENTITY_PLAN,'media_plan_sha256'=>BD_MEDIA_PLAN,'claim_sha256'=>hash_file('sha256',$claimPath),'runner_sha256'=>$input['runner_sha256'],'memberships'=>$members,
        'account_ids'=>array_column($users,'id'),'namespace'=>$namespace,'existing_employee_media'=>is_dir($namespace.'/employee-media')];
    $planHash=hash('sha256',json_encode($plan,JSON_THROW_ON_ERROR)); $planPath=$directory.'/binding-plan-'.$planHash.'.json'; if(!is_file($planPath)) lsSave($planPath,$plan);
    $summary=['binding_plan_sha256'=>$planHash,'accounts_to_create'=>9,'owners'=>2,'managers'=>1,'employees'=>6,'qa_memberships_to_disable'=>count($members),'catalog_assets'=>2512,'employee_assets'=>2853,'database'=>BD_DATABASE,'original_changed'=>false];
    if($action==='preview') { echo json_encode($summary+['application_bound'=>false,'database_writes'=>false],JSON_THROW_ON_ERROR).PHP_EOL;exit; }
    bdAssert(($input['plan_sha256']??'')===$planHash,'reviewed_binding_plan_changed');
    $runtimeLock=fopen(BD_ROOT.'/shared/retail-runtime-push.lock','c'); bdAssert($runtimeLock!==false && flock($runtimeLock,LOCK_EX|LOCK_NB),'push_runner_busy');
    bdAssert((int)bdRows($central,'SELECT GET_LOCK(?,5) AS acquired',['retail-store:'.BD_STORE])[0]['acquired']===1,'store_operation_busy');
    $backup=$directory.'/binding-'.bdUuid(); bdAssert(mkdir($backup,0700),'binding_journal_unavailable');
    $claimBefore=file_get_contents($claimPath);$oldRunnerBefore=file_get_contents($oldRunnerPath);
    $state=['store'=>$store,'memberships'=>bdRows($central,'SELECT * FROM store_memberships WHERE store_id=?',[BD_STORE]),'tokens'=>bdRows($central,'SELECT * FROM platform_personal_access_tokens WHERE store_id=?',[BD_STORE]),
        'devices'=>bdRows($central,'SELECT * FROM platform_push_devices WHERE store_id=?',[BD_STORE]),'queued_runs'=>bdRows($central,"SELECT * FROM platform_task_runs WHERE store_id=? AND status='queued'",[BD_STORE])];
    lsSave($backup.'/central-before.json',$state); lsSave($backup.'/claim-before.json',$claim); lsSave($backup.'/plan.json',$plan);
    bdAtomic($backup.'/cron-before.php',$oldRunnerBefore);
    $marker=['resource_uuid'=>bdUuid(),'store_uuid'=>BD_STORE];
    $tenant->exec('CREATE TABLE _retail_platform_identity (resource_uuid CHAR(36) PRIMARY KEY, store_uuid CHAR(36) NOT NULL) ENGINE=InnoDB');
    $markerCreated=true;
    bdSql($tenant,'INSERT INTO _retail_platform_identity(resource_uuid,store_uuid) VALUES (?,?)',array_values($marker));
    $newClaim=$claim; $newClaim['databases']['doctor_bike_preview']=['database'=>BD_DATABASE,'username'=>BD_DATABASE]+$marker;
    $central->beginTransaction();
    $locked=bdRows($central,'SELECT connection_config FROM stores WHERE id=? FOR UPDATE',[BD_STORE]);
    bdAssert(hash('sha256',$locked[0]['connection_config'])===$identity['store_profile_fingerprint'],'store_changed_during_binding');
    $revoked=bdSql($central,'DELETE FROM platform_personal_access_tokens WHERE store_id=?',[BD_STORE]);
    $devices=bdSql($central,'DELETE FROM platform_push_devices WHERE store_id=?',[BD_STORE]);
    bdSql($central,"UPDATE platform_task_runs SET status='failed',error_code='snapshot_replaced_qa',finished_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE store_id=? AND status='queued'",[BD_STORE]);
    bdSql($central,"UPDATE store_memberships SET status='disabled',auth_version=?,updated_at=UTC_TIMESTAMP() WHERE store_id=?",[bdUuid(),BD_STORE]);
    foreach($users as $user) {
        $id=bdUuid();
        bdSql($central,"INSERT INTO platform_users(id,name,email,password,status,is_super_admin,auth_version,created_at,updated_at) VALUES (?,?,?,?,'active',0,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())",[$id,$user['name'],strtolower(trim($user['email'])),$user['password'],bdUuid()]);
        bdSql($central,"INSERT INTO store_memberships(id,platform_user_id,store_id,tenant_user_id,role,status,auth_version,created_at,updated_at) VALUES (?,?,?,?,?,'active',?,UTC_TIMESTAMP(),UTC_TIMESTAMP())",[bdUuid(),$id,BD_STORE,$user['id'],$user['role'],bdUuid()]);
    }
    $newProfile=['driver'=>'mysql','host'=>'localhost','port'=>3306,'database'=>BD_DATABASE,'username'=>BD_DATABASE,'password'=>$input['database']['password']];
    $encryptedProfile=$cipher->encryptString(json_encode($newProfile,JSON_THROW_ON_ERROR));
    $operation=bdUuid();
    bdSql($central,"INSERT INTO tenant_operation_runs(id,store_id,kind,idempotency_key,status,step,attempts,details,started_at,finished_at,created_at,updated_at) VALUES (?,?,'provision',?,'succeeded','snapshot_bound',1,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP())",[$operation,BD_STORE,'snapshot-binding-'.$planHash,json_encode(['manual_preallocated'=>true,'source_sha256'=>$input['snapshot']['source_sha256']],JSON_THROW_ON_ERROR)]);
    bdSql($central,'INSERT INTO tenant_database_resources(id,store_id,operation_id,database_name,connection_config,database_created,created_at,updated_at) VALUES (?,?,?,?,?,1,UTC_TIMESTAMP(),UTC_TIMESTAMP())',[$marker['resource_uuid'],BD_STORE,$operation,BD_DATABASE,$encryptedProfile]);
    bdSql($central,'UPDATE stores SET database_name=?,connection_config=?,updated_at=UTC_TIMESTAMP() WHERE id=?',[BD_DATABASE,$encryptedProfile,BD_STORE]);
    if(is_dir($namespace.'/employee-media')) { bdAssert(rename($namespace.'/employee-media',$backup.'/previous-employee-media'),'old_media_preservation_failed');$moves[]=[$namespace.'/employee-media',$backup.'/previous-employee-media']; }
    foreach([['employee-media','employee-media'],['public/imported','public/imported'],['imported-media.json','imported-media.json']] as [$from,$to]) {
        bdAssert(rename($directory.'/files/'.$from,$namespace.'/'.$to),'media_namespace_promotion_failed'); $moves[]=[$directory.'/files/'.$from,$namespace.'/'.$to];
    }
    bdAtomic($claimPath,json_encode($newClaim,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
    bdAtomic($oldRunnerPath,$input['forwarder']);
    bdMarker($tenant,$newClaim['databases']['doctor_bike_preview']);
    bdAssert((int)bdRows($central,"SELECT COUNT(*) AS n FROM store_memberships WHERE store_id=? AND status='active'",[BD_STORE])[0]['n']===9,'binding_membership_verification_failed');
    $central->commit(); $committed=true;
    $result=$summary+['application_bound'=>true,'database_writes'=>true,'revoked_store_tokens'=>$revoked,'removed_qa_devices'=>$devices,'password_hashes_preserved'=>true,'cron_entry_preserved'=>true,'completed_at'=>gmdate('c')];
    lsSave($donePath,$result+['journal'=>basename($backup)]);
    echo json_encode($result,JSON_THROW_ON_ERROR).PHP_EOL;
} catch(Throwable $error) {
    if(!$committed) {
        if($central instanceof PDO && $central->inTransaction())$central->rollBack();
        foreach(array_reverse($moves) as [$from,$to])if(file_exists($to) && !file_exists($from))rename($to,$from);
        if(is_string($claimBefore))bdAtomic($claimPath,$claimBefore);
        if(is_string($oldRunnerBefore) && is_string($oldRunnerPath))bdAtomic($oldRunnerPath,$oldRunnerBefore);
        if($markerCreated && isset($tenant,$marker)) {
            $current=bdRows($tenant,'SELECT resource_uuid,store_uuid FROM _retail_platform_identity');
            if($current===[] || $current===[$marker])$tenant->exec('DROP TABLE _retail_platform_identity');
        }
    }
    $code=preg_match('/^[a-z_]{1,90}$/D',$error->getMessage())?$error->getMessage():'binding_unavailable';
    echo json_encode(['error'=>$code,'exception_type'=>get_class($error),
        'sql_state'=>$error instanceof PDOException?($error->errorInfo[0]??null):null,
        'driver_code'=>$error instanceof PDOException?($error->errorInfo[1]??null):null,
        'application_bound'=>$committed || ($store['database_name']??'')===BD_DATABASE,'original_changed'=>false,'probe'=>$GLOBALS['bdProbe']??null],JSON_THROW_ON_ERROR).PHP_EOL;exit(3);
}
