<?php

namespace App\Tenancy\Operations;

use App\Models\Platform\TenantDatabaseResource;
use App\Models\Platform\TenantOperationRun;
use Illuminate\Support\Str;
use PDO;

class TenantDatabaseAllocator
{
    public function allocate(TenantOperationRun $run): TenantDatabaseResource
    {
        if (config('tenant_operations.provisioner') === 'hostinger') {
            return app(HostingerTenantDatabase::class)->allocate($run);
        }
        if (config('tenant_operations.provisioner', 'mysql') !== 'mysql') {
            throw new OperationFailed('unknown_database_provisioner');
        }
        $resource = TenantDatabaseResource::where('operation_id', $run->id)->first();
        if (! $resource) {
            $id = (string) Str::uuid();
            $profile = ['driver' => 'mysql', 'host' => config('tenant_operations.host'),
                'port' => config('tenant_operations.port'), 'database' => 'rtp_'.str_replace('-', '', $id),
                'username' => 'rtp_'.substr(str_replace('-', '', $id), 0, 24), 'password' => bin2hex(random_bytes(32))];
            $resource = TenantDatabaseResource::create(['id' => $id, 'store_id' => $run->store_id,
                'operation_id' => $run->id, 'database_name' => $profile['database'], 'connection_config' => $profile]);
        }
        $profile = $resource->connection_config;
        if ($resource->store_id !== $run->store_id || $profile['database'] !== 'rtp_'.str_replace('-', '', $resource->id)
            || $resource->database_name !== $profile['database']
            || $profile['database'] === config('database.connections.platform.database')
            || $profile['host'] !== config('tenant_operations.host')
            || (int) $profile['port'] !== (int) config('tenant_operations.port')
            || $profile['username'] !== 'rtp_'.substr(str_replace('-', '', $resource->id), 0, 24)) {
            throw new OperationFailed('database_resource_mismatch');
        }
        $admin = $this->admin();
        $exists = $admin->prepare('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
        $exists->execute([$profile['database']]);
        if (! $exists->fetchColumn()) {
            $admin->exec('CREATE DATABASE `'.$profile['database'].'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
            $resource->update(['database_created' => true]);
        } elseif (! $resource->database_created) {
            // A crash before recording CREATE DATABASE is deliberately manual.
            throw new OperationFailed('unclaimed_database_collision');
        }
        $database = '`'.$profile['database'].'`';
        $tables = $admin->query('SHOW TABLES FROM '.$database)->fetchAll(PDO::FETCH_COLUMN);
        if (! in_array('_retail_platform_identity', $tables, true)) {
            if ($tables !== []) {
                throw new OperationFailed('unclaimed_nonempty_database');
            }
            $admin->exec('CREATE TABLE '.$database.'._retail_platform_identity (resource_uuid CHAR(36) PRIMARY KEY, store_uuid CHAR(36) NOT NULL) ENGINE=InnoDB');
            $statement = $admin->prepare('INSERT INTO '.$database.'._retail_platform_identity VALUES (?, ?)');
            $statement->execute([$resource->id, $resource->store_id]);
        }
        $identity = $admin->query('SELECT * FROM '.$database.'._retail_platform_identity')->fetchAll(PDO::FETCH_ASSOC);
        if (count($identity) !== 1 || $identity[0]['resource_uuid'] !== $resource->id || $identity[0]['store_uuid'] !== $run->store_id) {
            throw new OperationFailed('database_identity_mismatch');
        }
        $accountHost = config('tenant_operations.account_host');
        if (! in_array($accountHost, ['localhost', '127.0.0.1', '%'], true)) {
            throw new OperationFailed('invalid_database_account_host');
        }
        $account = $admin->quote($profile['username']).'@'.$admin->quote($accountHost);
        $admin->exec('CREATE USER IF NOT EXISTS '.$account.' IDENTIFIED BY '.$admin->quote($profile['password']));
        // Verify ownership of an existing account before granting anything.
        $this->connect($profile, false);
        // MySQL treats '_' as a wildcard in database GRANT patterns, even
        // inside backticks. Escape it so this account receives ONE schema.
        $grantDatabase = '`'.str_replace('_', '\\_', $profile['database']).'`';
        $admin->exec('GRANT ALL PRIVILEGES ON '.$grantDatabase.'.* TO '.$account);
        $this->connect($profile, true);

        return $resource->refresh();
    }

    public function assertIdentity(TenantDatabaseResource $resource, $connection): void
    {
        $identity = $connection->table('_retail_platform_identity')->get();
        if ($identity->count() !== 1 || $identity[0]->resource_uuid !== $resource->id || $identity[0]->store_uuid !== $resource->store_id) {
            throw new OperationFailed('database_identity_mismatch');
        }
    }

    private function admin(): PDO
    {
        if (! config('tenant_operations.enabled') || config('platform.mode') !== 'platform'
            || ! app()->runningInConsole() || ! config('tenant_operations.host') || ! config('tenant_operations.username')) {
            throw new OperationFailed('tenant_operations_not_configured');
        }
        $host = config('tenant_operations.host');
        $port = filter_var(config('tenant_operations.port'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        if (! $port || preg_match('/[;\s\x00]/', $host)) {
            throw new OperationFailed('invalid_provisioner_address');
        }

        return new PDO('mysql:host='.$host.';port='.$port.';charset=utf8mb4',
            config('tenant_operations.username'), config('tenant_operations.password'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
    }

    private function connect(array $profile, bool $selectDatabase): PDO
    {
        return new PDO('mysql:host='.$profile['host'].';port='.$profile['port'].';charset=utf8mb4'
            .($selectDatabase ? ';dbname='.$profile['database'] : ''), $profile['username'], $profile['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
    }
}
