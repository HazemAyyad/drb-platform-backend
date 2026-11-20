<?php

declare(strict_types=1);

// Fresh GitHub CI service only. Never imports data, drops a schema, or accepts
// user-supplied database names. Runtime tests use separate schema-only accounts.
if (getenv('GITHUB_ACTIONS') !== 'true' || getenv('APP_ENV') !== 'testing'
    || ! getenv('PHASE3_CI_ROOT_PASSWORD')) {
    fwrite(STDERR, "Refusing fixture creation outside an explicit GitHub test service.\n");
    exit(2);
}
$pdo = new PDO('mysql:host=127.0.0.1;port=3306;charset=utf8mb4', 'root', getenv('PHASE3_CI_ROOT_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$profiles = [];
foreach (['central', 'a', 'b'] as $key) {
    $database = 'retail_platform_phase3_test_'.$key.'_ci';
    $username = 'runtime_phase3_'.$key;
    $password = bin2hex(random_bytes(24));
    $pdo->exec('CREATE DATABASE `'.$database.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $pdo->exec('CREATE USER '.$pdo->quote($username)."@'%' IDENTIFIED BY ".$pdo->quote($password));
    $pdo->exec('GRANT ALL PRIVILEGES ON `'.$database.'`.* TO '.$pdo->quote($username)."@'%'");
    $profiles[$key] = ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 3306,
        'database' => $database, 'username' => $username, 'password' => $password,
        'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true];
}
$directory = dirname(__DIR__).'/.phase3';
if (! is_dir($directory)) {
    mkdir($directory, 0700, true);
}
file_put_contents($directory.'/connections.json', json_encode($profiles, JSON_THROW_ON_ERROR));
echo "Created isolated CI fixture schemas and restricted accounts.\n";
