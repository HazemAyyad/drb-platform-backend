<?php

declare(strict_types=1);

if (getenv('GITHUB_ACTIONS') !== 'true' || getenv('APP_ENV') !== 'testing' || ! getenv('PHASE4_CI_ROOT_PASSWORD')) {
    fwrite(STDERR, "Refusing fixture creation outside an explicit GitHub test service.\n");
    exit(2);
}
$pdo = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', 'root', getenv('PHASE4_CI_ROOT_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$database = 'retail_platform_phase4_test_central_ci';
$centralPassword = bin2hex(random_bytes(24));
$infraPassword = bin2hex(random_bytes(24));
$pdo->exec('CREATE DATABASE `'.$database.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
foreach (['phase4_central' => $centralPassword, 'phase4_infra' => $infraPassword] as $user => $password) {
    $pdo->exec('CREATE USER '.$pdo->quote($user)."@'%' IDENTIFIED BY ".$pdo->quote($password));
}
$pdo->exec('GRANT ALL PRIVILEGES ON `'.$database.'`.* TO phase4_central@\'%\'');
$pdo->exec('GRANT CREATE USER ON *.* TO phase4_infra@\'%\'');
// Prefix permission belongs ONLY to the infrastructure service. Each runtime
// account is granted one exact escaped schema by TenantDatabaseAllocator.
$pdo->exec('GRANT ALL PRIVILEGES ON `rtp\\_%`.* TO phase4_infra@\'%\' WITH GRANT OPTION');
$profiles = ['central' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 3306,
    'database' => $database, 'username' => 'phase4_central', 'password' => $centralPassword,
    'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true],
    'infra' => ['host' => '127.0.0.1', 'port' => 3306, 'username' => 'phase4_infra',
        'password' => $infraPassword, 'account_host' => '%']];
$directory = dirname(__DIR__).'/.phase4';
if (! is_dir($directory)) {
    mkdir($directory, 0700, true);
}
file_put_contents($directory.'/connections.json', json_encode($profiles, JSON_THROW_ON_ERROR));
echo "Created disposable phase 4 infrastructure and central accounts.\n";
