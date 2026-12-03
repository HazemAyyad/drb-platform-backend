<?php

// Embedded private operator helpers; no HTTP route and no user identity in Git.
function bdOwnerAccess(PDO $central,$cipher,array $claim,array $input,string $directory,string $timezone): array {
    $email=strtolower(trim((string)($input['principal_email']??'')));
    bdAssert(filter_var($email,FILTER_VALIDATE_EMAIL)!==false,'explicit_owner_identity_required');
    $accounts=bdRows($central,"SELECT u.* FROM platform_users u JOIN store_memberships m ON m.platform_user_id=u.id WHERE LOWER(u.email)=? AND u.status='active' AND u.is_super_admin=0 AND m.store_id=? AND m.status='active' AND m.role='owner'",[$email,BD_STORE]);
    bdAssert(count($accounts)===1,'existing_source_owner_required');$owner=$accounts[0];
    if($input['action']==='diagnose-owner')return bdOwnerProbe($central,$owner,$timezone);
    $store='33333333-3333-4333-8333-333333333333';
    $rows=bdRows($central,'SELECT id,database_name,connection_config FROM stores WHERE id=?',[$store]);
    bdAssert(count($rows)===1 && $rows[0]['database_name']==='u227071417_rp_tamayoz','second_store_scope_changed');
    $profile=json_decode($cipher->decryptString($rows[0]['connection_config']),true,32,JSON_THROW_ON_ERROR);
    bdAssert($profile['database']==='u227071417_rp_tamayoz' && $profile['username']==='u227071417_rp_tamayoz' && $profile['host']==='localhost','second_profile_scope_changed');
    $target=new PDO('mysql:host=localhost;dbname=u227071417_rp_tamayoz;charset=utf8mb4',$profile['username'],$profile['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
    bdMarker($target,$claim['databases']['altamayoz_preview']);
    $local=bdRows($target,'SELECT id,email,password,type,is_blocked,deleted_at FROM users WHERE LOWER(email)=?',[$email]);
    bdAssert(count($local)<=1,'second_identity_ambiguous');
    if($local)bdAssert($local[0]['type']==='admin' && !$local[0]['is_blocked'] && $local[0]['deleted_at']===null && hash_equals($local[0]['password'],$owner['password']),'second_identity_requires_review');
    $members=bdRows($central,'SELECT id,tenant_user_id,role,status FROM store_memberships WHERE store_id=? AND platform_user_id=?',[$store,$owner['id']]);
    if($members) {
        bdAssert(count($members)===1 && count($local)===1 && (int)$members[0]['tenant_user_id']===(int)$local[0]['id'] && $members[0]['role']==='owner' && $members[0]['status']==='active','second_membership_requires_review');
        return ['linked_stores'=>2,'role'=>'owner','already_linked'=>true,'original_changed'=>false];
    }
    $plan=['store_id'=>$store,'principal_id'=>$owner['id'],'credential_fingerprint'=>hash('sha256',$email.'|'.$owner['password']),
        'profile_fingerprint'=>hash('sha256',$rows[0]['connection_config']),'existing_local_id'=>$local?(int)$local[0]['id']:null,'role'=>'owner'];
    $digest=hash('sha256',json_encode($plan,JSON_THROW_ON_ERROR));$path=$directory.'/second-owner-plan-'.$digest.'.json';if(!is_file($path))lsSave($path,$plan);
    $report=['owner_plan_sha256'=>$digest,'linked_stores_after_apply'=>2,'role'=>'owner','local_admin_to_create'=>$local===[],'original_changed'=>false];
    if($input['action']==='owner-preview')return $report+['database_writes'=>false];
    bdAssert($input['action']==='owner-apply' && ($input['plan_sha256']??'')===$digest,'reviewed_second_owner_plan_required');
    bdAssert((int)bdRows($central,'SELECT GET_LOCK(?,5) AS acquired',['retail-store:'.$store])[0]['acquired']===1,'second_store_operation_busy');
    $created=null;$targetCommitted=false;
    try {
        $central->beginTransaction();$target->beginTransaction();
        bdRows($central,'SELECT id FROM stores WHERE id=? FOR UPDATE',[$store]);
        bdAssert(bdRows($central,'SELECT id FROM store_memberships WHERE store_id=? AND platform_user_id=?',[$store,$owner['id']])===[],'second_membership_changed');
        if(!$local) {
            bdSql($target,"INSERT INTO users(name,email,password,type,is_blocked,created_at,updated_at) VALUES (?,?,?,'admin',0,UTC_TIMESTAMP(),UTC_TIMESTAMP())",[$owner['name'],$email,$owner['password']]);
            $created=(int)$target->lastInsertId();$localId=$created;
        } else $localId=(int)$local[0]['id'];
        $membership=bdUuid();
        bdSql($central,"INSERT INTO store_memberships(id,platform_user_id,store_id,tenant_user_id,role,status,auth_version,created_at,updated_at) VALUES (?,?,?,?,'owner','active',?,UTC_TIMESTAMP(),UTC_TIMESTAMP())",[$membership,$owner['id'],$store,$localId,bdUuid()]);
        $target->commit();$targetCommitted=true;$central->commit();
        lsSave($directory.'/second-owner-applied-'.$digest.'.json',$plan+['membership_id'=>$membership,'tenant_user_id'=>$localId,'applied_at'=>gmdate('c')]);
        return $report+['database_writes'=>true,'linked_stores'=>2,'password_hash_preserved'=>true];
    } catch(Throwable $e) {
        if($central->inTransaction())$central->rollBack();if($target->inTransaction())$target->rollBack();
        if($targetCommitted && $created!==null && bdRows($central,'SELECT id FROM store_memberships WHERE store_id=? AND tenant_user_id=?',[$store,$created])===[])
            bdSql($target,'DELETE FROM users WHERE id=? AND email=? AND password=? AND type=\'admin\'',[$created,$email,$owner['password']]);
        throw $e;
    }
}
function bdProbeKeepalive(PDO &$central): void {
    try { bdRows($central,'SELECT 1 AS probe_keepalive'); }
    catch(PDOException $error) {
        if(!in_array((int)($error->errorInfo[1]??0),[2006,2013],true))throw $error;
        // Reconnect only the disposable probe metadata connection. Never retry a business write.
        $central=($GLOBALS['bdProbeCentralFactory'])();
        bdRows($central,'SELECT 1 AS probe_keepalive');
    }
}
function bdOwnerProbe(PDO $central,array $owner,string $timezone): array {
    $GLOBALS['bdProbe']=['phase'=>'owner_session'];
    $session=bdUuid();$secret=bin2hex(random_bytes(32));$tokens=[];
    $expires=(new DateTimeImmutable('now',new DateTimeZone($timezone)))->modify('+15 minutes')->format('Y-m-d H:i:s');
    bdSql($central,'INSERT INTO platform_sessions(id,platform_user_id,user_version,token_hash,expires_at,created_at,updated_at) VALUES (?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())',[$session,$owner['id'],$owner['auth_version'],hash('sha256',$secret),$expires]);
    try {
        $centralToken='rps_'.$session.'.'.$secret;
        [$status,$body]=bdHttp('/api/platform/stores','GET',$centralToken,'');$data=json_decode($body,true);
        bdAssert($status===200 && is_array($data['stores']??null),'owner_store_list_http_failed');
        $report=['store_count'=>count($data['stores']),'checks'=>[],'business_mutations'=>false];
        foreach($data['stores'] as $store) {
            bdAssert(in_array($store['id'],[BD_STORE,'33333333-3333-4333-8333-333333333333'],true),'owner_store_scope_changed');
            [$status,$body]=bdHttp('/api/platform/stores/'.$store['id'].'/switch','POST',$centralToken,'');$selection=json_decode($body,true);
            $GLOBALS['bdSwitchProbe']=['store_id'=>$store['id'],'http_status'=>$status,'code'=>preg_match('/^[a-z_]{1,90}$/D',(string)($selection['code']??''))?$selection['code']:null];
            bdAssert($status===200 && is_string($selection['store_token']??null),'owner_store_switch_http_failed');$token=$selection['store_token'];
            bdAssert(preg_match('/^rtp_([a-f0-9-]{36})\.[a-f0-9]{64}$/D',$token,$match)===1,'owner_probe_token_invalid');$tokens[]=$match[1];
            $probeProduct=null;
            $reportQuery=http_build_query(['from_date'=>date('Y-m-01'),'to_date'=>date('Y-m-d'),'currency'=>'شيكل']);
            foreach(['/api/employees','/api/admin/users','/api/working/times','/api/financial/dues','/api/all/instant/sales','/api/all/profit/sales',
                '/api/sales/daily-session/current','/api/sales/daily-session/current?session_type=sales_orders','/api/sales/daily-closing/pending','/api/sales/cancellation/pending',
                '/api/suspended/instant/sales/count','/api/ongoing/project','/api/all/products','/api/offer/packages/for-sale',
                '/api/sales/orders','/api/sales/returns','/api/sales/returns/people','/api/suspended/instant/sales',
                '/api/sales/daily-sessions','/api/sales/daily-sessions/open','/api/sales/daily-reopen/pending',
                '/api/cities','/api/delivery/companies','/api/all/customers','/api/all/sellers',
                '/api/get/shown/boxes','/api/get/hidden/boxes','/api/all/box/logs',
                '/api/get/products/list','/api/get/deleted/products','/api/get/product/size-options',
                '/api/products/quick-edit','/api/stock/size-option-presets','/api/store/sections','/api/product/tags',
                '/api/product/stock/negative','/api/get/all/categories','/api/get/all/subcategories','/api/get/all/projects',
                '/api/product/assembly/recipes','/api/product/assembly/operations','/api/product/assembly/products','/api/offer/packages',
                '/api/purchase/products/quick-create-options','/api/unfinished/bills','/api/finished/bills','/api/archived/bills',
                '/api/unmatched/bills','/api/securities/bills','/api/purchase/amanat','/api/purchase/discrepancies',
                '/api/purchase/returns','/api/purchase/returns/returnable-bills','/api/purchase/returns/direct-options',
                '/api/not-cashed/incoming/checks','/api/cashed/to/person/incoming/checks','/api/cancelled/incoming/checks',
                '/api/returned/incoming/checks','/api/cashed/incoming/checks','/api/cashed/to/box/incoming/checks','/api/archived/incoming/checks',
                '/api/not-cashed/outgoing/checks','/api/partially-paid/outgoing/checks','/api/cashed/to/person/outgoing/checks',
                '/api/cancelled/outgoing/checks','/api/returned/outgoing/checks','/api/cashed/outgoing/checks','/api/archived/outgoing/checks',
                '/api/general/incoming/checks/data','/api/general/outgoing/checks/data','/api/general/checks/data/first/page','/api/check-notification-rules',
                '/api/get/new/maintenances','/api/get/ongoing/maintenances','/api/get/ready/maintenances',
                '/api/get/delivered/maintenances','/api/get/archived/maintenances','/api/maintenance/services','/api/maintenance/services/search',
                '/api/maintenance/daily-session/current','/api/maintenance/daily-sessions/open','/api/maintenance/daily-sessions','/api/maintenance/daily-closing/pending',
                '/api/admin/accounting/accounts','/api/admin/accounting/periods','/api/admin/accounting/journal?'.$reportQuery,
                '/api/admin/accounting/trial-balance?'.$reportQuery,'/api/admin/accounting/income-statement?'.$reportQuery,
                '/api/admin/accounting/balance-sheet?'.$reportQuery,'/api/admin/accounting/cash-flow?'.$reportQuery,
                '/api/admin/accounting/aging?'.$reportQuery,'/api/admin/accounting/quality','/api/admin/accounting/reconciliation',
                '/api/admin/accounting-reports/sales?'.$reportQuery,'/api/admin/accounting-reports/sales-profit?'.$reportQuery,
                '/api/admin/accounting-reports/sales-purchases-expenses?'.$reportQuery,'/api/admin/accounting-reports/expenses?'.$reportQuery,
                '/api/admin/accounting-reports/expenses-summary?'.$reportQuery,'/api/admin/accounting-reports/income?'.$reportQuery,
                '/api/admin/accounting-reports/account-statement/people','/api/get/all/report/information',
                '/api/admin/reports/sales?'.$reportQuery,'/api/admin/reports/analytics?'.$reportQuery,
                '/api/admin/reports/data?type=balances&'.$reportQuery,'/api/admin/reports/people',
                '/api/get/all/assets','/api/get/all/asset/logs','/api/assets/depreciation/preview','/api/expenses/available-boxes',
                '/api/expenses/report','/api/get/all/expenses','/api/get/all/destructions','/api/get/all/treasuries','/api/all/file-boxes',
                '/api/get/all/files','/api/get/all/pictures','/api/get/all/papers','/api/debt-ledger/summary','/api/debt-ledger/people',
                '/api/debt-ledger/people-picker','/api/debt-ledger/categories',
                '/api/main/page/customers','/api/main/page/sellers','/api/admin/categories','/api/notes','/api/notes/users',
                '/api/products/images-zip-exports','/api/products/images-zip-exports/latest',
                '/api/banks','/api/sales/settings','/api/completed/special/tasks','/api/ongoing/special/tasks',
                '/api/canceled/special/tasks','/api/no-date/special/tasks',
                '/api/admin/notification-templates','/api/admin/notification-devices','/api/admin/notification-deliveries',
                '/api/admin/notification-audience-options','/api/admin/notification-employee-options','/api/admin/notification-audits',
                ...($store['id']===BD_STORE ? ['/api/social/dashboard','/api/social/conversations?channel=all','/api/social/products'] : [])] as $path) {
                if(in_array($path,['/api/debt-ledger/people','/api/debt-ledger/people-picker'],true))$path.='?type=customers';
                if($path==='/api/product/assembly/operations') {
                    if($probeProduct===null) {
                        $report['checks'][]=['store_id'=>$store['id'],'path'=>$path,'http_status'=>0,'body_status'=>null,'code'=>'probe_product_unavailable'];
                        continue;
                    }
                    $path.='?product_id='.$probeProduct;
                }
                $GLOBALS['bdProbe']=['phase'=>'owner_read','path'=>$path,'completed'=>count($report['checks'])];
                [$status,$body]=bdHttp($path,'GET',$token,$store['id']);$payload=json_decode($body,true);
                usleep(600000); // Honor the existing 120/minute tenant API limit.
                // The long HTTPS sweep otherwise leaves this CLI connection idle
                // until cleanup; keep it alive without touching business rows.
                bdProbeKeepalive($central);
                if($path==='/api/get/products/list' && $status===200 && ($payload['status']??null)==='success'
                    && filter_var($payload['products'][0]['product_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])!==false)
                    $probeProduct=(int)$payload['products'][0]['product_id'];
                $report['checks'][]=['store_id'=>$store['id'],'path'=>$path,'http_status'=>$status,'body_status'=>is_string($payload['status']??null)?substr($payload['status'],0,30):null,
                    'code'=>preg_match('/^[a-z_]{1,90}$/D',(string)($payload['code']??''))?$payload['code']:null];
            }
        }
        return $report;
    } finally {
        $GLOBALS['bdProbe']=['phase'=>'owner_cleanup','completed'=>count($report['checks']??[]),
            'checks'=>$report['checks']??[], 'switch'=>$GLOBALS['bdSwitchProbe']??null];
        bdProbeKeepalive($central);
        foreach($tokens as $id)bdSql($central,'DELETE FROM platform_personal_access_tokens WHERE id=?',[$id]);
        bdSql($central,'DELETE FROM platform_sessions WHERE id=?',[$session]);
    }
}
