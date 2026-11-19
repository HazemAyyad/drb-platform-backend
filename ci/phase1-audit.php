<?php

// Only runs against an explicitly named disposable local schema. Never reads
// .env, imports SQL, drops a database or executes migrate:fresh.
declare(strict_types=1);

use Database\Seeders\TenantBaselineSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

$root = dirname(__DIR__);
$database = (string) getenv('DB_DATABASE');
if (getenv('APP_ENV') !== 'testing'
    || getenv('RETAIL_DISPOSABLE_DB') !== $database
    || ! preg_match('/^retail_platform_phase1_(test|disposable)_[a-z0-9_]+$/D', $database)
    || ! in_array(getenv('DB_HOST'), ['127.0.0.1', 'localhost'], true)
    || getenv('DB_CONNECTION') !== 'mysql'
    || getenv('DATABASE_URL') || getenv('DB_URL')
    || is_file($root.'/.env') || is_file($root.'/bootstrap/cache/config.php')) {
    fwrite(STDERR, "Refusing audit outside an explicitly isolated disposable environment.\n");
    exit(2);
}

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

if (config('database.default') !== 'mysql'
    || config('database.connections.mysql.database') !== $database) {
    throw new RuntimeException('Resolved connection does not match the disposable schema.');
}
Http::preventStrayRequests();
$resolved = DB::selectOne('SELECT DATABASE() AS db');
if ($resolved->db !== $database) {
    throw new RuntimeException('Connected database differs from the disposable schema.');
}

$directory = $root.'/.phase1';
if (! is_dir($directory)) {
    mkdir($directory, 0700, true);
}
$attempt = date('Ymd-His');
$code = Artisan::call('migrate', ['--force' => true]);
$output = Artisan::output();
file_put_contents($directory.'/migrate-'.$attempt.'.log', $output);
echo $output;
$seedCode = null;
if ($code === 0) {
    $seedCode = Artisan::call('db:seed', ['--class' => TenantBaselineSeeder::class, '--force' => true]);
    file_put_contents($directory.'/seed-'.$attempt.'.log', Artisan::output());
    echo Artisan::output();
}
$tables = DB::select('SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME', [$database]);
$columns = DB::select('SELECT TABLE_NAME AS table_name, COLUMN_NAME AS name, COLUMN_TYPE AS type, IS_NULLABLE AS nullable FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME, ORDINAL_POSITION', [$database]);
$migrations = Schema::hasTable('migrations')
    ? DB::table('migrations')->orderBy('id')->pluck('migration')->all() : [];
$report = ['database' => $database, 'migration_exit_code' => $code, 'seed_exit_code' => $seedCode,
    'migration_count' => count($migrations), 'migrations' => $migrations,
    'table_count' => count($tables), 'tables' => $tables, 'columns' => $columns];
file_put_contents($directory.'/schema-audit.json', json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n");
echo "\nAudit: ".count($migrations).' migrations, '.count($tables)." tables.\n";
exit($code ?: ($seedCode ?? 1));
