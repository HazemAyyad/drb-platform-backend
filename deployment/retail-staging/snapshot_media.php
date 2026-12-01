<?php

// Embedded by content hash into the named-quarantine operator, not an HTTP API.
function lmRelease(array $input): void {
    $release=$input['release']['private_release']??'';
    lsAssert(preg_match('~^'.preg_quote(LS_ROOT,'~').'/releases/[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}-[a-f0-9]{8}$~D',$release)===1
        && realpath($release)===$release,'claimed_media_release_required');
    lsAssert(json_decode(file_get_contents($release.'/staging-release.json'),true,64,JSON_THROW_ON_ERROR)===$input['release'],'media_release_manifest_changed');
    $active=json_decode(file_get_contents(LS_ROOT.'/shared/active-release.json'),true,16,JSON_THROW_ON_ERROR);
    lsAssert(($active['release']??'')===basename($release),'active_media_release_changed');
    $sources=['app/Services/Platform/ImportedMedia.php','app/Services/Platform/EmployeePrivateMedia.php',
        'app/Services/Platform/SafeImportedSvg.php','app/Services/Storefront/PublicStoreProduct.php','app/Http/Controllers/Platform/PublicStoreController.php'];
    lsAssert(array_keys($input['media_sources']??[])===$sources,'media_source_scope');
    foreach($sources as $source)lsAssert(is_file($release.'/'.$source) && !is_link($release.'/'.$source)
        && hash_file('sha256',$release.'/'.$source)===$input['media_sources'][$source],'deploy_exact_media_contract_first');
    require_once $release.'/vendor/autoload.php';
    $env=Dotenv\Dotenv::parse(file_get_contents($release.'/.env'));
    lsAssert(($env['APP_ENV']??'')==='staging' && ($env['PLATFORM_MODE']??'')==='platform'
        && ($env['PLATFORM_DB_HOST']??'')==='localhost' && ($env['PLATFORM_DB_DATABASE']??'')==='u227071417_rp_central'
        && ($env['PLATFORM_DB_USERNAME']??'')==='u227071417_rp_central','media_central_scope');
    $central=new PDO('mysql:host=localhost;dbname=u227071417_rp_central;charset=utf8mb4','u227071417_rp_central',
        $env['PLATFORM_DB_PASSWORD'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $claim=json_decode(file_get_contents(LS_ROOT.'/shared/database-claim.json'),true,32,JSON_THROW_ON_ERROR);
    $marker=$central->query('SELECT resource_uuid FROM _retail_platform_identity')->fetchAll(PDO::FETCH_COLUMN);
    lsAssert(count($marker)===1 && $marker[0]===$claim['databases']['central']['resource_uuid'],'media_central_identity_changed');
    $query=$central->prepare('SELECT COUNT(*) FROM stores WHERE database_name=?');$query->execute([LS_DATABASE]);
    lsAssert((int)$query->fetchColumn()===0,'media_preparation_requires_unbound_quarantine');
}
function lmReference(string $value): ?string {
    $url=parse_url($value);
    if($url===false || isset($url['host']) && !in_array(strtolower($url['host']),['dr-bike.shop','www.dr-bike.shop'],true))return null;
    if(isset($url['scheme']) && !in_array(strtolower($url['scheme']),['http','https'],true))return null;
    $path=ltrim(rawurldecode($url['path']??''),'/');
    if(str_starts_with($path,'public/'))$path=substr($path,7);
    if(str_contains($path,'\\') || str_contains($path,"\0") || array_intersect(explode('/',$path),['','.','..']))return null;
    return $path;
}
function lmPublicFields(): array {
    return ['normal_image_products.imageUrl','view_image_products.imageUrl','image3d_products.imageUrl','size_colors.image_url',
        'categories.imageUrl','sub_categories.imageUrl','online_store_banners.image_path','online_store_categories.image_path',
        'online_store_popup_campaigns.image_path','online_store_media_presentations.store_media_path','products.videoUrl'];
}
function lmPlan(PDO $db,string $directory,array $receipt): array {
    $id='11111111-1111-4111-8111-111111111111';$publicFields=lmPublicFields();
    $public=[];
    foreach($publicFields as $field)foreach($receipt['references'][$field]??[] as $source)$public[$source]=true;
    $files=[];$references=[];$unsupported=[];
    foreach($receipt['files'] as $source=>$metadata) {
        $name=basename($metadata['path']);
        lsAssert(preg_match('/^[a-f0-9]{64}\.[a-z0-9]{1,6}$/D',$name)===1 && $metadata['path']==='legacy-assets/'.$name,'prepared_media_name_scope');
        $path=$directory.'/files/'.$metadata['path'];
        lsAssert(is_file($path) && !is_link($path) && realpath($path)===$path && filesize($path)===$metadata['bytes']
            && hash_file('sha256',$path)===$metadata['sha256'],'copied_media_changed_before_plan');
        $mime=mime_content_type($path);$extension=pathinfo($name,PATHINFO_EXTENSION);
        $safeSvg=$mime==='image/svg+xml' && $extension==='svg' && App\Services\Platform\SafeImportedSvg::valid(file_get_contents($path));
        if(isset($public[$source]) && !(in_array($mime,['image/jpeg','image/png','image/webp','image/gif'],true)
            && in_array($extension,['jpg','jpeg','png','webp','gif'],true) || $mime==='video/mp4' && $extension==='mp4' || $safeSvg))$unsupported[$mime]=($unsupported[$mime]??0)+1;
        $files[$name]=['path'=>(isset($public[$source])?'public/imported/':'employee-media/ImportedAssets/').$name,
            'bytes'=>$metadata['bytes'],'sha256'=>$metadata['sha256']];
        if($safeSvg)$files[$name]['safe_svg']=true;
        if(isset($public[$source]))$references['tenants/'.$id.'/public/imported/'.$name]=$name;
    }
    foreach($receipt['references'] as $field=>$paths)foreach($paths as $reference=>$source) {
        $name=basename($receipt['files'][$source]['path']);
        lsAssert(!isset($references[$reference]) || $references[$reference]===$name,'ambiguous_imported_media_reference');
        $references[$reference]=$name;
    }
    $updates=[];$counts=[];
    foreach($publicFields as $field) {
        [$table,$column]=explode('.',$field);
        foreach($db->query('SELECT id,`'.$column.'` AS value FROM `'.$table.'` WHERE `'.$column.'` IS NOT NULL')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if($row['value']==='')continue;
            $reference=lmReference($row['value']);$source=$receipt['references'][$field][$reference]??null;
            lsAssert(is_string($source) && isset($receipt['files'][$source]),'public_media_reference_not_prepared');
            $name=basename($receipt['files'][$source]['path']);$target='tenants/'.$id.'/public/imported/'.$name;
            if($row['value']!==$target) {$updates[]=['table'=>$table,'column'=>$column,'id'=>$row['id'],'before'=>$row['value'],'after'=>$target];$counts[$field]=($counts[$field]??0)+1;}
        }
    }
    ksort($files);ksort($references);ksort($counts);
    return ['format'=>1,'source_database'=>LS_DATABASE,'source_receipt_sha256'=>hash_file('sha256',$directory.'/other-assets-complete.json'),
        'registry'=>['format'=>1,'store_id'=>$id,'files'=>$files,'references'=>$references],
        'updates'=>$updates,'update_counts'=>$counts,'public_file_count'=>count($public),'unsupported_public_mimes'=>$unsupported];
}
function lmSummary(array $plan,string $hash,bool $applied): array {
    $oversize=[];$largest=[];$safeSvg=0;
    foreach($plan['registry']['files'] as $name=>$file)if(str_starts_with($file['path'],'public/')) {
        $kind=str_ends_with($name,'.mp4')?'video':(str_ends_with($name,'.svg')?'svg':'image');
        $limit=($kind==='video'?50:($kind==='svg'?1:10))*1024*1024;
        $largest[$kind]=max($largest[$kind]??0,$file['bytes']);
        if($file['bytes']>$limit)$oversize[$kind]=($oversize[$kind]??0)+1;
        if(($file['safe_svg']??false)===true)$safeSvg++;
    }
    return ['media_plan_sha256'=>$hash,'imported_files'=>count($plan['registry']['files']),'public_files'=>$plan['public_file_count'],
        'private_files'=>count($plan['registry']['files'])-$plan['public_file_count'],'catalog_url_updates'=>$plan['update_counts'],
        'unsupported_public_mimes'=>$plan['unsupported_public_mimes'],'public_over_delivery_limit'=>$oversize,
        'largest_public_bytes'=>$largest,'approved_static_svg_files'=>$safeSvg,
        'media_prepared'=>$applied,'application_bound'=>false,'original_files_changed'=>false];
}
function lsMediaPrepare(PDO $db,array $input,string $directory): array {
    lmRelease($input);
    $receiptPath=$directory.'/other-assets-complete.json';
    lsAssert(is_file($receiptPath) && !is_link($receiptPath),'copied_asset_receipt_required');
    $receipt=json_decode(file_get_contents($receiptPath),true,64,JSON_THROW_ON_ERROR);
    lsAssert(($receipt['source_database']??'')===LS_DATABASE && count($receipt['files']??[])===2512,'audited_asset_receipt_required');
    $snapshotHash=$input['snapshot']['source_sha256'];
    $planPath=$directory.'/imported-media-plan-v2-'.$snapshotHash.'.json';
    if(is_file($planPath)) {
        lsAssert(!is_link($planPath),'private_media_plan_required');$plan=json_decode(file_get_contents($planPath),true,64,JSON_THROW_ON_ERROR);
        lsAssert($plan['source_receipt_sha256']===hash_file('sha256',$receiptPath),'copied_asset_plan_changed');
    } else {$plan=lmPlan($db,$directory,$receipt);$plan['source_snapshot_sha256']=$snapshotHash;lsSave($planPath,$plan);}
    $hash=hash_file('sha256',$planPath);
    lsAssert(($plan['format']??null)===1 && ($plan['source_database']??'')===LS_DATABASE
        && ($plan['registry']['store_id']??'')==='11111111-1111-4111-8111-111111111111'
        && count($plan['registry']['files']??[])===2512 && ($plan['source_snapshot_sha256']??'')===$snapshotHash,'media_plan_scope');
    if($input['action']==='media-plan')return lmSummary($plan,$hash,false);
    lsAssert(($input['media_plan_sha256']??'')===$hash && $plan['unsupported_public_mimes']===[],'reviewed_compatible_media_plan_required');
    $finished=$directory.'/imported-media-prepared-'.$snapshotHash.'.json';
    if(is_file($finished)) {
        lsAssert(!is_link($finished) && json_decode(file_get_contents($finished),true,64,JSON_THROW_ON_ERROR)['media_plan_sha256']===$hash,'prepared_media_plan_changed');
        lsCounts($db,$input['snapshot'],true);
        foreach($plan['updates'] as $update) {
            lsAssert(in_array(($update['table']??'').'.'.($update['column']??''),lmPublicFields(),true),'media_plan_update_scope');
            $query=$db->prepare('SELECT `'.$update['column'].'` FROM `'.$update['table'].'` WHERE id=?');$query->execute([$update['id']]);
            lsAssert($query->fetchColumn()===$update['after'],'prepared_catalog_reference_changed');
        }
        return lmSummary($plan,$hash,true)+['replayed'=>true];
    }
    foreach($plan['registry']['files'] as $name=>$metadata) {
        lsAssert(is_string($name) && preg_match('/^[a-f0-9]{64}\.[a-z0-9]{1,6}$/D',$name)===1
            && in_array($metadata['path']??'', ['public/imported/'.$name,'employee-media/ImportedAssets/'.$name],true)
            && is_int($metadata['bytes']??null) && $metadata['bytes']>0 && preg_match('/^[a-f0-9]{64}$/D',$metadata['sha256']??'')===1,'media_plan_file_scope');
        $target=$directory.'/files/'.$metadata['path'];$source=$directory.'/files/legacy-assets/'.$name;
        $relative=explode('/',dirname($metadata['path']));$parent=$directory.'/files';
        foreach($relative as $part) {$parent.='/'.$part;lsAssert(!is_link($parent),'prepared_media_link_rejected');if(!is_dir($parent))lsAssert(mkdir($parent,0700),'prepared_media_directory_failed');lsAssert(realpath($parent)===$parent,'prepared_media_directory_scope');}
        lsAssert(!is_link($source) && !is_link($target),'prepared_media_link_rejected');
        if(!is_file($target))lsAssert(is_file($source) && filesize($source)===$metadata['bytes'] && hash_file('sha256',$source)===$metadata['sha256']
            && rename($source,$target),'prepared_media_move_failed');
        lsAssert(is_file($target) && filesize($target)===$metadata['bytes'] && hash_file('sha256',$target)===$metadata['sha256'],'prepared_media_content_changed');
    }
    $registry=$directory.'/files/imported-media.json';
    if(is_file($registry))lsAssert(!is_link($registry) && json_decode(file_get_contents($registry),true,64,JSON_THROW_ON_ERROR)===$plan['registry'],'prepared_media_registry_changed');
    else lsSave($registry,$plan['registry']);
    lsCounts($db,$input['snapshot'],true);$changed=0;
    $db->beginTransaction();
    try {
        foreach($plan['updates'] as $update) {
            lsAssert(in_array(($update['table']??'').'.'.($update['column']??''),lmPublicFields(),true)
                && ctype_digit((string)($update['id']??'')) && is_string($update['before']??null)
                && isset($plan['registry']['references'][$update['after']??'']),'media_plan_update_scope');
            $query=$db->prepare('SELECT `'.$update['column'].'` FROM `'.$update['table'].'` WHERE id=? FOR UPDATE');$query->execute([$update['id']]);$current=$query->fetchColumn();
            if($current===$update['after'])continue;
            lsAssert($current===$update['before'],'catalog_media_value_changed');
            $query=$db->prepare('UPDATE `'.$update['table'].'` SET `'.$update['column'].'`=? WHERE id=?');$query->execute([$update['after'],$update['id']]);
            lsAssert($query->rowCount()===1,'catalog_media_update_failed');$changed++;
        }
        lsCounts($db,$input['snapshot'],true);$db->commit();
    } catch(Throwable $error) {if($db->inTransaction())$db->rollBack();throw $error;}
    lsSave($finished,['media_plan_sha256'=>$hash,'catalog_urls_changed'=>$changed,'created_at'=>gmdate(DATE_ATOM)]);
    return lmSummary($plan,$hash,true)+['catalog_urls_changed'=>$changed,'database_writes'=>true];
}
