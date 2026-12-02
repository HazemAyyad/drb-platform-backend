<?php
declare(strict_types=1);
// Private CLI-only additive schema operation. No ERP rows, env or original DB.
const RS_ROOT='/home/u227071417/retail-platform-staging';
const RS_CENTRAL='u227071417_rp_central';
const RS_SHOPS=['11111111-1111-4111-8111-111111111111'=>'u227071417_rp_drbike_new','33333333-3333-4333-8333-333333333333'=>'u227071417_rp_tamayoz'];
function rsAssert(bool $condition,string $code): void { if(!$condition) throw new RuntimeException($code); }
function rsRead(string $path): array { rsAssert(is_file($path)&&!is_link($path),'regular_private_file_required'); return json_decode(file_get_contents($path),true,64,JSON_THROW_ON_ERROR); }
try {
 rsAssert(PHP_SAPI==='cli','cli_only'); ini_set('display_errors','0'); umask(0077);ob_start();
 $input=json_decode(stream_get_contents(STDIN),true,64,JSON_THROW_ON_ERROR);
 rsAssert(in_array($input['action']??'', ['preview','apply'],true),'explicit_schema_action_required');
 $manifest=$input['release'];$release=$manifest['private_release']??'';
 rsAssert(preg_match('~^'.preg_quote(RS_ROOT,'~').'/releases/[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}-[a-f0-9]{8}$~D',$release)===1 && realpath($release)===$release,'release_scope_changed');
 rsAssert(rsRead($release.'/staging-release.json')===$manifest && rsRead(RS_ROOT.'/shared/active-release.json')['release']===basename($release),'release_manifest_changed');
 require $release.'/vendor/autoload.php';$env=Dotenv\Dotenv::parse(file_get_contents($release.'/.env'));
 rsAssert(($env['PLATFORM_DB_DATABASE']??'')===RS_CENTRAL && ($env['PLATFORM_DB_USERNAME']??'')===RS_CENTRAL && ($env['DB_DATABASE']??'')==='retail_unscoped_forbidden','isolated_environment_required');
 $app=require $release.'/bootstrap/app.php';$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
 $central=Illuminate\Support\Facades\DB::connection('platform');
 rsAssert($central->selectOne('SELECT DATABASE() AS name')->name===RS_CENTRAL,'central_identity_changed');
 $claim=rsRead(RS_ROOT.'/shared/database-claim.json');
 $identity=$central->table('_retail_platform_identity')->first();
 rsAssert($identity && $identity->resource_uuid===$claim['databases']['central']['resource_uuid'],'central_claim_changed');
 $sources=['central'=>'database/platform-migrations/2026_12_02_000002_create_platform_provider_calls.php','tenant'=>'database/migrations/2026_12_02_000001_create_platform_mail_outbox_table.php'];
 foreach($sources as $kind=>$source) rsAssert(isset($input['sources'][$source]) && hash_file('sha256',$release.'/'.$source)===$input['sources'][$source],'reviewed_migration_source_changed');
 $report=['schema'=>1,'action'=>$input['action'],'database_operations'=>false,'targets'=>[]];
 $inspect=function($db,string $database,string $source,string $table,bool $apply) use(&$report,$release){
  rsAssert($db->selectOne('SELECT DATABASE() AS name')->name===$database,'database_selector_changed');
  $name=pathinfo($source,PATHINFO_FILENAME);$schema=$db->getSchemaBuilder();
  $logged=$db->table('migrations')->where('migration',$name)->exists(); $exists=$schema->hasTable($table);
  rsAssert(!$exists || $logged,'unrecorded_target_table_requires_review');
  rsAssert(!$logged || $exists,'recorded_target_table_missing');
  $report['targets'][]=['database'=>$database,'migration'=>$name,'table'=>$table,'already_applied'=>$logged];
  if($apply && !$logged){
   $migration=require $release.'/'.$source;
   $migration->up();
   $db->table('migrations')->insert(['migration'=>$name,'batch'=>(int)$db->table('migrations')->max('batch')+1]);
   rsAssert($schema->hasTable($table),'additive_schema_not_created');$report['database_operations']=true;
  }
 };
 // Preview every target before any DDL. Original and old QA profiles are denied.
 $inspect($central,RS_CENTRAL,$sources['central'],'platform_provider_calls',false);
 $stores=[];
 foreach(RS_SHOPS as $id=>$database){
  $store=App\Models\Platform\Store::findOrFail($id); $profile=$store->connection_config;
  rsAssert($store->database_name===$database && $profile['database']===$database && $profile['username']===$database && $profile['host']==='localhost','tenant_profile_changed');
  $stores[]=$store;
  app(App\Tenancy\Operations\StoreOperationLock::class)->run($id,fn()=>app(App\Tenancy\Runtime\RuntimeScope::class)->run($store,fn($db)=>$inspect($db,$database,$sources['tenant'],'platform_mail_outbox',false)));
 }
 $preview=$report;
 if($input['action']==='apply'){
  $backup=RS_ROOT.'/shared/runtime-schema-before-'.bin2hex(random_bytes(10)).'.json';
  $stream=fopen($backup,'x');rsAssert(is_resource($stream),'schema_preview_backup_failed');
  rsAssert(fwrite($stream,json_encode($preview,JSON_THROW_ON_ERROR))>0,'schema_preview_backup_failed');fclose($stream);chmod($backup,0600);
  $report['targets']=[];
  $inspect($central,RS_CENTRAL,$sources['central'],'platform_provider_calls',true);
  foreach($stores as $store) app(App\Tenancy\Operations\StoreOperationLock::class)->run($store->id,fn()=>app(App\Tenancy\Runtime\RuntimeScope::class)->run($store,fn($db)=>$inspect($db,RS_SHOPS[$store->id],$sources['tenant'],'platform_mail_outbox',true)));
  $report['preview_backup']=$backup;
 }
 rsAssert(!app(App\Tenancy\TenantContext::class)->active(),'tenant_context_not_cleared');
 ob_end_clean();echo json_encode($report,JSON_THROW_ON_ERROR).PHP_EOL;
} catch(Throwable $error){while(ob_get_level())ob_end_clean();$code=preg_match('/^[a-z_]{1,90}$/D',$error->getMessage())?$error->getMessage():'runtime_schema_failed';echo json_encode(['error'=>$code,'type'=>get_class($error)]).PHP_EOL;exit(3);}
