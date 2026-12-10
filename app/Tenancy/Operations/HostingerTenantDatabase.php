<?php

namespace App\Tenancy\Operations;

use App\Models\Platform\TenantDatabaseResource;
use App\Models\Platform\TenantOperationRun;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use PDO;
use PDOException;

final class HostingerTenantDatabase
{
    public function configured(): bool
    {
        $tokenFile = (string) config('tenant_operations.hostinger.token_file');

        return preg_match('/^u[0-9]+$/D', (string) config('tenant_operations.hostinger.account')) === 1
            && filter_var(config('tenant_operations.hostinger.website'), FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            && in_array(config('tenant_operations.host'), ['localhost', '127.0.0.1'], true)
            && (int) config('tenant_operations.port') === 3306
            && $tokenFile !== '' && is_file($tokenFile) && ! is_link($tokenFile) && is_readable($tokenFile);
    }

    public function allocate(TenantOperationRun $run): TenantDatabaseResource
    {
        if (! app()->runningInConsole() || ! config('tenant_operations.enabled')
            || config('platform.mode') !== 'platform' || ! $this->configured()) {
            throw new OperationFailed('hostinger_provisioner_unavailable');
        }
        $resource = TenantDatabaseResource::where('operation_id', $run->id)->first();
        if (! $resource) {
            $id = (string) Str::uuid();
            $name = $this->name($id);
            $profile = [
                'driver' => 'mysql', 'host' => config('tenant_operations.host'), 'port' => 3306,
                'database' => $name, 'username' => $name,
                'password' => 'Aa1'.bin2hex(random_bytes(21)),
            ];
            $resource = TenantDatabaseResource::create([
                'id' => $id, 'operation_id' => $run->id, 'store_id' => $run->store_id,
                'database_name' => $name, 'connection_config' => $profile,
            ]);
        }
        $profile = $resource->connection_config;
        $name = $this->name($resource->id);
        if ($resource->store_id !== $run->store_id || $resource->database_name !== $name
            || $profile['database'] !== $name || $profile['username'] !== $name
            || $name === config('database.connections.platform.database')
            || $profile['driver'] !== 'mysql' || $profile['host'] !== config('tenant_operations.host')
            || (int) $profile['port'] !== 3306) {
            throw new OperationFailed('database_resource_mismatch');
        }

        // Only the original random password can recover a database created before a lost response.
        $pdo = $this->connect($profile);
        if (! $pdo && ! $resource->database_created) {
            $this->createDatabase($profile);
            $pdo = $this->connect($profile);
        }
        if (! $pdo) {
            throw new OperationFailed('hostinger_database_unavailable');
        }
        $this->claim($pdo, $resource);
        $resource->update(['database_created' => true]);

        return $resource;
    }

    private function name(string $id): string
    {
        return config('tenant_operations.hostinger.account').'_rp'.substr(str_replace('-', '', $id), 0, 12);
    }

    private function createDatabase(array $profile): void
    {
        $file = config('tenant_operations.hostinger.token_file');
        $token = trim((string) @file_get_contents($file, length: 4097));
        if (! preg_match('/^[\x21-\x7e]{16,4096}$/D', $token)) {
            throw new OperationFailed('hostinger_token_invalid');
        }
        $account = config('tenant_operations.hostinger.account');
        try {
            $response = Http::withToken($token)->acceptJson()->asJson()
                ->withoutRedirecting()->connectTimeout(5)->timeout(25)
                ->post("https://developers.hostinger.com/api/hosting/v1/accounts/{$account}/databases", [
                    'name' => $profile['database'],
                    'user' => $profile['username'],
                    'password' => $profile['password'],
                    'website_domain' => config('tenant_operations.hostinger.website'),
                ]);
        } catch (ConnectionException) {
            throw new OperationFailed('hostinger_api_unavailable');
        }
        if (! $response->successful()) {
            throw new OperationFailed(match ($response->status()) {
                401, 403 => 'hostinger_api_not_authorized',
                409, 422 => 'hostinger_database_creation_rejected',
                429 => 'hostinger_api_rate_limited',
                default => 'hostinger_api_unavailable',
            });
        }
    }

    private function connect(array $profile): ?PDO
    {
        try {
            return new PDO('mysql:host='.$profile['host'].';port=3306;dbname='.$profile['database'].';charset=utf8mb4',
                $profile['username'], $profile['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
        } catch (PDOException) {
            return null;
        }
    }

    private function claim(PDO $pdo, TenantDatabaseResource $resource): void
    {
        if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== $resource->database_name) {
            throw new OperationFailed('database_identity_mismatch');
        }
        $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        if ($tables === [] && ! $resource->database_created) {
            $pdo->exec('CREATE TABLE _retail_platform_identity (resource_uuid CHAR(36) PRIMARY KEY, store_uuid CHAR(36) NOT NULL) ENGINE=InnoDB');
            $tables = ['_retail_platform_identity'];
        }
        if (! in_array('_retail_platform_identity', $tables, true)) {
            throw new OperationFailed('unclaimed_nonempty_database');
        }
        $rows = $pdo->query('SELECT resource_uuid,store_uuid FROM _retail_platform_identity')->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === [] && $tables === ['_retail_platform_identity'] && ! $resource->database_created) {
            $pdo->prepare('INSERT INTO _retail_platform_identity VALUES (?, ?)')->execute([$resource->id, $resource->store_id]);

            return;
        }
        if ($rows !== [['resource_uuid' => $resource->id, 'store_uuid' => $resource->store_id]]) {
            throw new OperationFailed('database_identity_mismatch');
        }
    }
}
