<?php

declare(strict_types=1);

// Compile actual Phase 8 CREATE migrations to MySQL SQL WITHOUT a PDO connection.
// An attempted database connection fails immediately; no local database is used.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$container = new Illuminate\Container\Container;
Illuminate\Support\Facades\Facade::setFacadeApplication($container);
$connection = new class(static function (): never {
    throw new RuntimeException('This SQL compilation check must never connect.');
}, 'synthetic_schema', '', ['name' => 'ddl_compilation_only']) extends Illuminate\Database\MySqlConnection {
    // Laravel's date grammar asks these methods directly, even in pretend mode.
    // Supply the compiler dialect without allowing a PDO metadata connection.
    public function isMaria(): bool { return false; }
    public function getServerVersion(): string { return '8.0.36'; }
};
$schema = $connection->getSchemaBuilder();
$schema->blueprintResolver(static fn ($connection, $table, $callback) =>
    new Illuminate\Database\Schema\Blueprint($connection, $table, $callback));
Illuminate\Support\Facades\Schema::swap($schema);
$problems = [];
$count = 0;
foreach (glob(dirname(__DIR__, 2).'/database/migrations/2026_11_*.php') as $path) {
    if (! str_contains(file_get_contents($path), 'Schema::create(')) {
        continue;
    }
    $queries = $connection->pretend(static fn () => (require $path)->up());
    $count++;
    foreach ($queries as $query) {
        preg_match_all('/`([^`]+)`/', $query['query'], $matches);
        foreach ($matches[1] as $identifier) {
            if (strlen($identifier) > 64) {
                $problems[] = ['migration' => basename($path), 'identifier' => $identifier, 'length' => strlen($identifier)];
            }
        }
    }
}
echo json_encode(['compiled_migrations' => $count, 'database_connected' => false, 'invalid_identifiers' => $problems], JSON_PRETTY_PRINT).PHP_EOL;
exit($problems === [] ? 0 : 2);
