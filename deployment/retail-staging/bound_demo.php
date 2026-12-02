<?php

function bdInsert(PDO $db,string $table,array $values): int {
    bdAssert(preg_match('/^[a-z_]+$/D',$table)===1,'demo_table_rejected');
    $columns=$db->query('SHOW COLUMNS FROM `'.$table.'`')->fetchAll(PDO::FETCH_COLUMN);
    bdAssert(array_diff(array_keys($values),$columns)===[],'demo_column_missing');
    foreach(array_keys($values) as $key)bdAssert(preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D',$key)===1,'demo_column_rejected');
    bdSql($db,'INSERT INTO `'.$table.'` (`'.implode('`,`',array_keys($values)).'`) VALUES ('.implode(',',array_fill(0,count($values),'?')).')',array_values($values));
    return (int)$db->lastInsertId();
}
function bdDemo(PDO $central,PDO $source,$cipher,array $claim,array $input,string $directory,string $filesRoot): array {
    $targetId='33333333-3333-4333-8333-333333333333';
    $labels=[BD_STORE=>'دكتور بايك',$targetId=>'التميّز'];
    $destination=bdRows($central,'SELECT connection_config,database_name FROM stores WHERE id=?',[$targetId])[0];
    $profile=json_decode($cipher->decryptString($destination['connection_config']),true,32,JSON_THROW_ON_ERROR);
    bdAssert($destination['database_name']==='u227071417_rp_tamayoz' && $profile['database']==='u227071417_rp_tamayoz' && $profile['username']==='u227071417_rp_tamayoz' && $profile['host']==='localhost','demo_target_scope');
    $target=new PDO('mysql:host=localhost;dbname=u227071417_rp_tamayoz;charset=utf8mb4',$profile['username'],$profile['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    bdMarker($target,$claim['databases']['altamayoz_preview']);
    $done=$directory.'/tamayoz-demo-products-complete.json';
    if(is_file($done)) {
        $receipt=bdJson($done);
        foreach($receipt['products'] as $row)bdAssert(count(bdRows($target,'SELECT id FROM products WHERE id=?',[$row['target_id']]))===1,'copied_demo_product_missing');
        return ['already_completed'=>true,'products_copied'=>count($receipt['products']),'labels'=>$labels,'original_changed'=>false];
    }
    $fields=['nameAr','nameEng','nameAbree','descriptionAr','descriptionEng','descriptionAbree','normailPrice','wholesalePrice','min_sale_price','price','model','manufactureYear','discount'];
    $rows=bdRows($source,"SELECT p.*,l.id AS source_listing_id,l.name_translations,l.description_translations,l.minimum_sale_quantity,l.retail_enabled,l.wholesale_enabled,l.wholesale_min_quantity,l.wholesale_eligibility FROM products p LEFT JOIN online_store_listings l ON l.product_id=p.id WHERE p.deleted_at IS NULL AND p.normailPrice>0 AND p.is_sale_blocked=0 AND NOT EXISTS(SELECT 1 FROM sizes s JOIN size_colors v ON v.sizeId=s.id WHERE s.itemId=p.id) ORDER BY p.id LIMIT 300");
    $sourceRoot=$filesRoot.'/tenants/'.BD_STORE; $targetRoot=$filesRoot.'/tenants/'.$targetId;
    bdAssert(realpath($sourceRoot)===$sourceRoot && realpath($targetRoot)===$targetRoot,'demo_files_scope');
    $registry=bdJson($sourceRoot.'/imported-media.json'); $items=[];
    foreach($rows as $row) {
        $images=bdRows($source,'SELECT id,imageUrl FROM normal_image_products WHERE itemId=? ORDER BY id LIMIT 1',[$row['id']]);
        if(!$images)continue;$image=$images[0]['imageUrl'];
        $prefix='tenants/'.BD_STORE.'/public/imported/';if(!str_starts_with($image,$prefix))continue;
        $name=substr($image,strlen($prefix));$meta=$registry['files'][$name]??null;
        if(!preg_match('/^[a-f0-9]{64}\.(png|jpe?g|webp|gif)$/D',$name) || !is_array($meta) || $meta['bytes']>5242880)continue;
        $path=$sourceRoot.'/'.$meta['path'];
        bdAssert(is_file($path) && !is_link($path) && hash_file('sha256',$path)===$meta['sha256'],'demo_source_image_changed');
        $items[]=['product'=>array_intersect_key($row,array_flip($fields)),'source_id'=>(int)$row['id'],'listing'=>array_intersect_key($row,array_flip(['name_translations','description_translations','minimum_sale_quantity','retail_enabled','wholesale_enabled','wholesale_min_quantity','wholesale_eligibility'])),
            'image'=>['name'=>$name,'sha256'=>$meta['sha256'],'bytes'=>$meta['bytes']]];
        if(count($items)===10)break;
    }
    bdAssert(count($items)>0,'copyable_demo_products_required');
    $category=bdRows($target,'SELECT id FROM categories ORDER BY id LIMIT 1');$categoryId=$category?(int)$category[0]['id']:null;
    $actor=bdRows($target,"SELECT id FROM users WHERE type='admin' AND is_blocked=0 AND deleted_at IS NULL ORDER BY id LIMIT 1");bdAssert(count($actor)===1,'demo_target_admin_required');
    $plan=['source_database'=>BD_DATABASE,'target_database'=>'u227071417_rp_tamayoz','target_store'=>$targetId,'labels'=>$labels,
        'target_product_count'=>(int)$target->query('SELECT COUNT(*) FROM products')->fetchColumn(),'category_id'=>$categoryId,'actor_id'=>(int)$actor[0]['id'],'products'=>$items];
    $hash=hash('sha256',json_encode($plan,JSON_THROW_ON_ERROR));$planPath=$directory.'/demo-plan-'.$hash.'.json';if(!is_file($planPath))lsSave($planPath,$plan);
    $summary=['demo_plan_sha256'=>$hash,'products_to_copy'=>count($items),'labels'=>$labels,'source_database_changed'=>false,'original_changed'=>false,'stock_policy'=>'zero_until_store_enters_stock'];
    if($input['action']==='demo-preview')return $summary+['database_writes'=>false];
    bdAssert(($input['plan_sha256']??'')===$hash,'reviewed_demo_plan_required');
    $acquired=[];$created=[];$committed=false;
    try {
        foreach([BD_STORE,$targetId] as $id){bdAssert((int)bdRows($central,'SELECT GET_LOCK(?,5) AS n',['retail-store:'.$id])[0]['n']===1,'demo_store_busy');$acquired[]=$id;}
        $before=['stores'=>bdRows($central,'SELECT * FROM stores WHERE id IN (?,?)',[BD_STORE,$targetId]),'brands'=>bdRows($central,'SELECT * FROM store_brandings WHERE store_id IN (?,?)',[BD_STORE,$targetId])];
        if(!is_file($directory.'/demo-before-'.$hash.'.json'))lsSave($directory.'/demo-before-'.$hash.'.json',$before);
        $central->beginTransaction();
        $now=date('Y-m-d H:i:s');
        foreach($labels as $id=>$name) {
            bdSql($central,'UPDATE stores SET name=?,updated_at=UTC_TIMESTAMP() WHERE id=? AND name<>?',[$name,$id,$name]);
            bdSql($central,'UPDATE store_brandings SET display_name=?,version=version+1,updated_at=UTC_TIMESTAMP() WHERE store_id=? AND display_name<>?',[$name,$id,$name]);
        }
        $central->commit();$target->beginTransaction();
        if(!is_dir($targetRoot.'/public/demo-products'))bdAssert(mkdir($targetRoot.'/public/demo-products',0700),'demo_image_directory_failed');
        bdAssert(realpath($targetRoot.'/public/demo-products')===$targetRoot.'/public/demo-products','demo_image_namespace_changed');
        $storeCategory=bdInsert($target,'online_store_categories',['parent_id'=>null,'name_translations'=>json_encode(['ar'=>'منتجات مختارة','en'=>'Selected products']),
            'description_translations'=>json_encode(['ar'=>'تشكيلة منتجات']), 'is_active'=>1,'sort_order'=>100,'created_at'=>$now,'updated_at'=>$now]);
        $records=[];
        foreach($items as $item) {
            $next=(int)$target->query('SELECT COALESCE(MAX(id),0)+1 FROM products')->fetchColumn();
            $newPath=$targetRoot.'/public/demo-products/'.$item['image']['name'];
            if(is_file($newPath))bdAssert(!is_link($newPath) && hash_file('sha256',$newPath)===$item['image']['sha256'],'demo_destination_image_conflict');
            else {
                $out=fopen($newPath,'x');$in=fopen($sourceRoot.'/public/imported/'.$item['image']['name'],'rb');bdAssert($out!==false && $in!==false,'demo_image_open_failed');
                try{bdAssert(stream_copy_to_stream($in,$out)===$item['image']['bytes'],'demo_image_copy_failed');}finally{fclose($in);fclose($out);}chmod($newPath,0600);$created[]=$newPath;
            }
            bdAssert(hash_file('sha256',$newPath)===$item['image']['sha256'],'demo_image_hash_changed');
            $image='tenants/'.$targetId.'/public/demo-products/'.$item['image']['name'];
            bdInsert($target,'products',$item['product']+['id'=>$next,'product_code'=>(string)$next,'category_id'=>$categoryId,'stock'=>0,'isShow'=>1,'is_sale_blocked'=>0,
                'userIdAdd'=>(int)$actor[0]['id'],'dateAdd'=>$now,'created_at'=>$now,'updated_at'=>$now]);
            $normal=bdInsert($target,'normal_image_products',['itemId'=>$next,'imageUrl'=>$image,'created_at'=>$now,'updated_at'=>$now]);
            $listingValues=$item['listing'];
            $listingValues=array_filter($listingValues,fn($value)=>$value!==null)+['minimum_sale_quantity'=>1,'retail_enabled'=>1,'wholesale_enabled'=>0,'wholesale_min_quantity'=>null,'wholesale_eligibility'=>'approved_accounts'];
            if(empty($listingValues['name_translations']) || $listingValues['name_translations']==='[]')$listingValues['name_translations']=json_encode(['ar'=>$item['product']['nameAr'],'en'=>$item['product']['nameEng']],JSON_THROW_ON_ERROR);
            if(empty($listingValues['description_translations']) || $listingValues['description_translations']==='[]')$listingValues['description_translations']=json_encode(['ar'=>$item['product']['descriptionAr']?:$item['product']['nameAr']],JSON_THROW_ON_ERROR);
            $listing=bdInsert($target,'online_store_listings',$listingValues+['product_id'=>$next,'status'=>'published','readiness_state'=>'complete','readiness_issues'=>'[]',
                'is_new'=>0,'is_featured'=>1,'show_on_home'=>1,'show_as_offer'=>0,'sort_order'=>100+$next,'view_count'=>0,'created_at'=>$now,'updated_at'=>$now,'published_at'=>$now]);
            bdInsert($target,'online_store_media_presentations',['online_store_listing_id'=>$listing,'source_type'=>'normal_image','source_id'=>$normal,'is_main'=>1,'is_visible'=>1,'sort_order'=>0,'created_at'=>$now,'updated_at'=>$now]);
            bdInsert($target,'online_store_category_listing',['online_store_category_id'=>$storeCategory,'online_store_listing_id'=>$listing]);
            $records[]=['source_id'=>$item['source_id'],'target_id'=>$next,'listing_id'=>$listing,'image_sha256'=>$item['image']['sha256']];
        }
        $target->commit();$committed=true;
        lsSave($done,['plan_sha256'=>$hash,'products'=>$records,'created_at'=>gmdate('c'),'stock'=>0,'labels'=>$labels]);
        return $summary+['database_writes'=>true,'products_copied'=>count($records),'files_copied'=>count($created)];
    } catch(Throwable $error) {
        if(!$committed){if($central->inTransaction())$central->rollBack();if($target->inTransaction())$target->rollBack();foreach($created as $path)if(is_file($path)&&!is_link($path))unlink($path);}
        throw $error;
    } finally {foreach($acquired as $id)bdRows($central,'SELECT RELEASE_LOCK(?) AS n',['retail-store:'.$id]);}
}
