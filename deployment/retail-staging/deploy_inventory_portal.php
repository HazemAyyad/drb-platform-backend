<?php
declare(strict_types=1);
function ipAssert(bool $condition,string $code): void { if(!$condition) throw new RuntimeException($code); }
function ipJson(string $path): array { ipAssert(is_file($path)&&!is_link($path),'regular_manifest_required');return json_decode(file_get_contents($path),true,64,JSON_THROW_ON_ERROR); }
function ipAtomic(string $path,string $data): void { $tmp=$path.'.'.bin2hex(random_bytes(8));$f=fopen($tmp,'x');ipAssert(is_resource($f),'private_temp_failed');ipAssert(fwrite($f,$data)===strlen($data),'private_write_failed');fclose($f);chmod($tmp,0600);ipAssert(rename($tmp,$path),'private_promotion_failed'); }
try {
 ipAssert(PHP_SAPI==='cli','cli_only');umask(0077);
 $input=$envelope['payload']; $manifest=$input['release'];$release=$manifest['private_release'];
 $root='/home/u227071417/retail-platform-staging';
 ipAssert(preg_match('~^'.preg_quote($root,'~').'/releases/[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}-[a-f0-9]{8}$~D',$release)===1 && realpath($release)===$release,'release_scope_changed');
 ipAssert(ipJson($root.'/scope.json')===['schema'=>1,'domain'=>'retail-platform.dr-bike.shop','public_root'=>'/home/u227071417/domains/dr-bike.shop/public_html/retail-platform'],'platform_scope_changed');
 ipAssert(ipJson($release.'/staging-release.json')===$manifest && ipJson($root.'/shared/active-release.json')['release']===basename($release),'release_metadata_changed');
 $allowed=['app/Services/Platform/InventoryWebScope.php','app/Http/Middleware/InventoryWebParameters.php','app/Http/Middleware/InventoryWebAccess.php','app/Http/Middleware/EnsureApplicationMode.php','app/Http/Controllers/InventoryWebController.php','routes/inventory-web.php','resources/views/inventory-web/login.blade.php','resources/views/inventory-web/index.blade.php','public/inventory-web/portal.css','public/inventory-web/workflow.css','public/inventory-web/portal.js','app/Services/StockImagesZipExportService.php','app/Tenancy/Runtime/OwnedShiplyGateway.php'];
 if($input['employee_compat_only']??false)$allowed=['app/Services/Platform/GeneralDataWorkspace.php','app/Services/Platform/EmployeePrivateMedia.php','app/Http/Controllers/API/SpecialTasks.php','app/Http/Controllers/API/TaskConversionController.php','app/Http/Controllers/API/SalesSettingsController.php','app/Services/Platform/EmployeeManagementWorkspace.php','app/Tenancy/TenantRuntime.php','app/Http/Controllers/API/EmployeePointsController.php','app/Http/Resources/EmployeePointsLogResource.php','app/Tenancy/Operations/TenantExecution.php','app/Services/Platform/InventoryWebScope.php','app/Services/Platform/SharedDebtStatement.php','app/Services/Platform/BoxesWorkspace.php','app/Http/Controllers/API/Deposits.php'];
 if($input['integrations_only']??false)$allowed=['app/Services/Platform/ReportsWorkspace.php','app/Http/Controllers/API/AppSettingsController.php','app/Tenancy/Runtime/PushPresentation.php','app/Tenancy/Runtime/PushRegistry.php','app/Tenancy/Runtime/PlatformEmployeeNotificationService.php','app/Http/Controllers/API/AdminNotificationSettingsController.php','app/Services/Platform/NotificationWorkspace.php','app/Http/Controllers/API/SmartHomeController.php', 'app/Services/Platform/SmartHomeWorkspace.php', 'app/Http/Controllers/API/SocialCenterController.php', 'app/Http/Middleware/EnsureApplicationMode.php', 'app/Services/Meta/MetaMessagingService.php', 'app/Services/Platform/EmployeeOperationsWorkspace.php', 'app/Services/Platform/EmployeePrivateMedia.php', 'app/Services/Platform/MetaMedia.php', 'app/Services/Platform/MetaRemoteMedia.php', 'app/Services/Platform/SocialWorkspace.php', 'app/Services/Social/LinkPreviewService.php', 'app/Tenancy/Runtime/IntegrationConnections.php', 'app/Tenancy/Runtime/TaskHandlers.php', 'app/Tenancy/Runtime/OwnedMetaTransport.php', 'app/Tenancy/Runtime/MetaConversationPoll.php', 'app/Tenancy/TenantRuntime.php', 'config/platform_runtime.php', 'routes/api.php'];
 $changes=[];
 foreach($input['files'] as $name=>$item){
  ipAssert(in_array($name,$allowed,true),'source_not_allowlisted'); $path=$release.'/'.$name;
  $parent=dirname($path);while(!file_exists($parent))$parent=dirname($parent);
  ipAssert(realpath($parent)===$parent && !is_link($path),'linked_source_denied');
  $exists=is_file($path);$before=$exists ? file_get_contents($path) : null;
  ipAssert(($before === null ? null : hash('sha256',$before))===$item['before'],'source_baseline_changed');
  $after=base64_decode($item['content'],true);ipAssert(is_string($after) && hash('sha256',$after)===$item['after'],'payload_integrity_failed');
  if(str_ends_with($name,'.php')) token_get_all($after,TOKEN_PARSE);
  if($after !== $before)$changes[$name]=['before'=>$before,'after'=>$after];
 }
 if(!$input['apply']){ echo json_encode(['preview'=>true,'files'=>array_keys($changes),'database_operations'=>false,'server_writes'=>false]).PHP_EOL;exit; }
 $backup=$root.'/shared/portal-code-'.bin2hex(random_bytes(12));ipAssert(mkdir($backup,0700),'backup_directory_failed');
 ipAtomic($backup.'/manifest-before.json',json_encode($manifest,JSON_THROW_ON_ERROR));$promoted=[];$index=0;$hashes=[];
 try {
  foreach($changes as $name=>$item){
   if($item['before'] !== null)ipAtomic($backup.'/'.$index.'-before', $item['before']);
   ipAtomic($backup.'/'.$index.'-next',$item['after']);$index++;$hashes[$name]=hash('sha256',$item['after']);
  }
  ipAtomic($backup.'/files.json',json_encode($hashes,JSON_THROW_ON_ERROR));
  // New services and assets before the global middleware that admits the portal.
  $priority=fn($name)=>match($name){'app/Tenancy/Operations/TenantExecution.php'=>-1,'routes/api.php'=>3,'app/Http/Middleware/EnsureApplicationMode.php'=>2,'app/Tenancy/TenantRuntime.php'=>1,default=>0};
  $names=array_keys($changes);usort($names,fn($a,$b)=>$priority($a)<=>$priority($b));
  foreach($names as $name){
   $path=$release.'/'.$name;$parent=dirname($path);if(!is_dir($parent))ipAssert(mkdir($parent,0700,true),'source_directory_failed');
   ipAssert(realpath($parent)===$parent,'source_parent_changed');
   $before=$changes[$name]['before'];ipAssert(($before===null ? !file_exists($path) : hash_file('sha256',$path)===hash('sha256',$before)),'source_changed_before_promotion');
   ipAtomic($path,$changes[$name]['after']);$promoted[]=$name;
  }
  foreach($hashes as $name=>$hash)ipAssert(hash_file('sha256',$release.'/'.$name)===$hash,'promoted_integrity_failed');
  $manifest['runtime_patches'][]=['revision'=>$input['revision'],'purpose'=>($input['integrations_only']??false)?'owned-tuya-meta-integration':(($input['employee_compat_only']??false)?'employee-compatibility-finishing':'inventory-portal-finishing'),'database_operations'=>false,'files'=>$hashes];
  ipAtomic($release.'/staging-release.json',json_encode($manifest,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
 } catch(Throwable $error){
  foreach(array_reverse($promoted) as $name){if($changes[$name]['before']===null)unlink($release.'/'.$name);else ipAtomic($release.'/'.$name,$changes[$name]['before']);}
  throw $error;
 }
 echo json_encode(['applied'=>true,'files'=>count($changes),'backup'=>$backup,'database_operations'=>false,'release'=>$manifest],JSON_THROW_ON_ERROR).PHP_EOL;
} catch(Throwable $error){echo json_encode(['error'=>preg_match('/^[a-z_]{1,90}$/D',$error->getMessage())?$error->getMessage():'portal_code_promotion_failed','type'=>get_class($error)]).PHP_EOL;exit(3);}
