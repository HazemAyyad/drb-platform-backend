<?php
declare(strict_types=1);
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
    echo json_encode(bdOwnerProbe($central,$accounts[0],$env['APP_TIMEZONE'] ?? 'Asia/Hebron'),JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $error) {
    echo json_encode(['error'=>preg_match('/^[a-z_]{1,90}$/D',$error->getMessage()) ? $error->getMessage() : 'refresh_acceptance_failed','type'=>get_class($error),'probe'=>$GLOBALS['bdProbe'] ?? null],JSON_THROW_ON_ERROR).PHP_EOL; exit(3);
}
