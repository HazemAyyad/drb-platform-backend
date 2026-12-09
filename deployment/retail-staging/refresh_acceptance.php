<?php
declare(strict_types=1);
function raDashboardReads(PDO $central,array $owner,string $timezone,bool $dailySession=false): array {
    $checks = [];
    foreach ([BD_STORE,'33333333-3333-4333-8333-333333333333'] as $store) {
        $member = bdRows($central,"SELECT id,auth_version FROM store_memberships WHERE store_id=? AND platform_user_id=? AND status='active'",[$store,$owner['id']])[0];
        $id = bdUuid(); $secret = bin2hex(random_bytes(32)); $token = 'rtp_'.$id.'.'.$secret;
        $expiry = (new DateTimeImmutable('now',new DateTimeZone($timezone)))->modify('+10 minutes')->format('Y-m-d H:i:s');
        bdSql($central,'INSERT INTO platform_personal_access_tokens(id,platform_user_id,store_id,membership_id,membership_version,token_hash,expires_at,created_at,updated_at) VALUES (?,?,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())',[$id,$owner['id'],$store,$member['id'],$member['auth_version'],hash('sha256',$secret),$expiry]);
        try {
            $paths=$dailySession ? ['sales/daily-session/current?session_type=sales_orders'] : ['admin/home/page/data','online-store/dashboard','online-store/listings','online-store/categories','online-store/settings','online-store/home-sections','online-store/banners','online-store/promotions','online-store/coupons'];
            foreach ($paths as $path) {
                [$status,$body] = bdHttp('/api/'.$path,'GET',$token,$store); $data = json_decode($body,true);
                $ok = $status === 200 && is_array($data) && ($dailySession ? array_key_exists('daily_session',$data) : isset($data['data'])) && ($data['status'] ?? 'success') === 'success';
                if ($path === 'admin/home/page/data') $ok = $ok && is_array($data['data']['dashboard_badges'] ?? null);
                $checks[] = ['store_id'=>$store,'path'=>$path,'http_status'=>$status,'passed'=>$ok,
                    'badges'=>$path === 'admin/home/page/data' ? ($data['data']['dashboard_badges'] ?? null) : null];
            }
        } finally { bdSql($central,'DELETE FROM platform_personal_access_tokens WHERE id=?',[$id]); }
    }
    return ['probe'=>'dashboard_store_reads','checks'=>$checks,'scope'=>'read_endpoints_with_disposable_auth'];
}
function raEmployeeImages(PDO $central,array $owner,string $timezone): array {
    $member = bdRows($central,"SELECT id,auth_version FROM store_memberships WHERE store_id=? AND platform_user_id=? AND status='active'",[BD_STORE,$owner['id']])[0];
    $id = bdUuid(); $secret = bin2hex(random_bytes(32)); $token = 'rtp_'.$id.'.'.$secret;
    $expiry = (new DateTimeImmutable('now',new DateTimeZone($timezone)))->modify('+10 minutes')->format('Y-m-d H:i:s');
    bdSql($central,'INSERT INTO platform_personal_access_tokens(id,platform_user_id,store_id,membership_id,membership_version,token_hash,expires_at,created_at,updated_at) VALUES (?,?,?,?,?,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())',[$id,$owner['id'],BD_STORE,$member['id'],$member['auth_version'],hash('sha256',$secret),$expiry]);
    try {
        [$status,$body] = bdHttp('/api/employees','GET',$token); $data = json_decode($body,true);
        bdAssert($status === 200 && ($data['status'] ?? '') === 'success','image_probe_employees_failed');
        $urls = [];
        $walk = function($value) use (&$walk,&$urls): void {
            if (is_array($value)) { foreach ($value as $entry) $walk($entry); return; }
            if (!is_string($value)) return;
            $url = parse_url($value);
            if (($url['scheme'] ?? '') === 'https' && ($url['host'] ?? '') === 'retail-platform.dr-bike.shop'
                && str_starts_with($url['path'] ?? '','/api/platform-media/'.BD_STORE.'/') && str_contains($url['path'],'/EmployeeImages/')) $urls[$value] = true;
        };
        $walk($data); $selected = array_slice(array_keys($urls),0,6); bdAssert(count($selected) >= 4,'image_probe_samples_missing');
        $results = [];
        for ($round=0;$round<3;$round++) {
            $multi = curl_multi_init(); $handles = [];
            foreach ($selected as $ordinal=>$url) {
                $handle = curl_init($url); curl_setopt_array($handle,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_TIMEOUT=>25,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);
                curl_multi_add_handle($multi,$handle); $handles[$ordinal] = $handle;
            }
            do { curl_multi_exec($multi,$active); if ($active) curl_multi_select($multi,1); } while ($active);
            foreach ($handles as $ordinal=>$handle) {
                $body = curl_multi_getcontent($handle); $http = (int)curl_getinfo($handle,CURLINFO_HTTP_CODE); $mime = curl_getinfo($handle,CURLINFO_CONTENT_TYPE);
                $decoded = json_decode($body,true); $code = is_array($decoded) ? ($decoded['code'] ?? null) : null;
                $results[] = ['round'=>$round+1,'image_ordinal'=>$ordinal+1,'http_status'=>$http,'image_response'=>str_starts_with((string)$mime,'image/'),'code'=>is_string($code) && preg_match('/^[a-z_]{1,90}$/D',$code) ? $code : null];
                curl_multi_remove_handle($multi,$handle); curl_close($handle);
            }
            curl_multi_close($multi);
        }
        return ['probe'=>'concurrent_employee_images','unique_images'=>count($selected),'checks'=>$results,'business_mutations'=>false];
    } finally { bdSql($central,'DELETE FROM platform_personal_access_tokens WHERE id=?',[$id]); }
}
try {
    umask(0077); ini_set('display_errors','0'); ini_set('log_errors','0');
    if (PHP_SAPI !== 'cli') throw new RuntimeException('cli_only');
    eval(base64_decode($envelope['binding_helpers'],true)); eval(base64_decode($envelope['owner_helpers'],true));
    $input = $envelope['payload']; $manifest = $input['release']; $release = $manifest['private_release'] ?? '';
    bdAssert(preg_match('~^'.preg_quote(BD_ROOT,'~').'/releases/[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}-[a-f0-9]{8}$~D',$release) === 1 && realpath($release) === $release,'acceptance_release_scope_changed');
    bdAssert(bdJson($release.'/staging-release.json') === $manifest && bdJson(BD_ROOT.'/shared/active-release.json')['release'] === basename($release),'acceptance_release_changed');
    $receipt = bdJson(BD_ROOT.'/shared/refresh-'.substr('b67bb5f05e2735ae047367099687720f9fb2f8f38f4ee815d2d4f34ffa4f51ab',0,24).'/cutover-complete.json');
    bdAssert(($receipt['application_bound'] ?? false) === true && ($receipt['to_database'] ?? '') === 'u227071417_rp_drbike_next','acceptance_completed_cutover_required');
    require $release.'/vendor/autoload.php'; $env = Dotenv\Dotenv::parse(file_get_contents($release.'/.env'));
    bdAssert(($env['PLATFORM_DB_DATABASE'] ?? '') === 'u227071417_rp_central' && ($env['PLATFORM_DB_USERNAME'] ?? '') === 'u227071417_rp_central' && ($env['DB_DATABASE'] ?? '') === 'retail_unscoped_forbidden','acceptance_environment_changed');
    $GLOBALS['bdProbeCentralFactory'] = static fn()=>new PDO('mysql:host=localhost;dbname=u227071417_rp_central;charset=utf8mb4','u227071417_rp_central',$env['PLATFORM_DB_PASSWORD'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $central = ($GLOBALS['bdProbeCentralFactory'])(); $claim = bdJson(BD_ROOT.'/shared/database-claim.json');
    bdMarker($central,$claim['databases']['central']);
    bdAssert(bdRows($central,'SELECT database_name FROM stores WHERE id=?',[BD_STORE]) === [['database_name'=>'u227071417_rp_drbike_next']],'acceptance_store_binding_changed');
    $email = strtolower(trim((string)($input['principal_email'] ?? '')));
    bdAssert(filter_var($email,FILTER_VALIDATE_EMAIL) !== false,'explicit_acceptance_owner_required');
    $accounts = bdRows($central,"SELECT u.* FROM platform_users u JOIN store_memberships m ON m.platform_user_id=u.id WHERE LOWER(u.email)=? AND u.status='active' AND u.is_super_admin=0 AND m.store_id=? AND m.status='active' AND m.role='owner'",[$email,BD_STORE]);
    bdAssert(count($accounts) === 1,'acceptance_owner_not_found');
    $result = match ($input['probe'] ?? '') {
        'daily-session-reads' => raDashboardReads($central,$accounts[0],$env['APP_TIMEZONE'] ?? 'Asia/Hebron',true),
        'employee-images' => raEmployeeImages($central,$accounts[0],$env['APP_TIMEZONE'] ?? 'Asia/Hebron'),
        'dashboard-reads' => raDashboardReads($central,$accounts[0],$env['APP_TIMEZONE'] ?? 'Asia/Hebron'),
        default => bdOwnerProbe($central,$accounts[0],$env['APP_TIMEZONE'] ?? 'Asia/Hebron'),
    };
    echo json_encode($result,JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    echo json_encode(['error'=>preg_match('/^[a-z_]{1,90}$/D',$error->getMessage()) ? $error->getMessage() : 'refresh_acceptance_failed','type'=>get_class($error),'probe'=>$GLOBALS['bdProbe'] ?? null],JSON_THROW_ON_ERROR).PHP_EOL; exit(3);
}
