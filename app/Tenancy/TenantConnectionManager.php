<?php

namespace App\Tenancy;

use Illuminate\Support\Facades\DB;

final class TenantConnectionManager
{
    public function connect(TenantContext $context): void
    {
        $store = $context->store();
        try {
            $profile = $store->connection_config;
        } catch (\Throwable) {
            throw new TenantAccessDenied('tenant_database_unavailable', 503);
        }
        if (! is_array($profile) || empty($store->database_name)
            || ($profile['database'] ?? null) !== $store->database_name
            || $store->database_name === config('database.connections.platform.database')) {
            throw new TenantAccessDenied('tenant_database_unavailable', 503);
        }
        $driver = $profile['driver'] ?? null;
        if ($driver === 'sqlite' && app()->environment('testing')) {
            $config = ['driver' => 'sqlite', 'database' => $store->database_name, 'prefix' => '', 'foreign_key_constraints' => true];
        } elseif ($driver === 'mysql' && preg_match('/^[A-Za-z0-9_]+$/D', $store->database_name)
            && is_string($profile['host'] ?? null) && $profile['host'] !== ''
            && is_string($profile['username'] ?? null) && $profile['username'] !== ''
            && is_string($profile['password'] ?? null)
            && filter_var($profile['port'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]])) {
            $config = array_intersect_key($profile, array_flip(['driver', 'database', 'host', 'port', 'username', 'password']))
                + ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true];
        } else {
            throw new TenantAccessDenied('tenant_database_unavailable', 503);
        }
        $name = $context->connectionName();
        DB::purge($name);
        config()->set('database.connections.'.$name, $config);
        DB::setDefaultConnection($name);
        try {
            for ($attempt = 0; ; $attempt++) {
                try {
                    DB::connection($name)->getPdo();
                    break;
                } catch (\PDOException $error) {
                    // No business SQL has run. Retry only a transient socket/connect
                    // failure, never a statement, credentials error or transaction.
                    if ((int) ($error->errorInfo[1] ?? 0) !== 2002 || $attempt >= 2) {
                        throw $error;
                    }
                    DB::purge($name);
                    // Spread reconnects across the host's per-second admission window.
                    usleep($attempt === 0 ? mt_rand(150000, 350000) : mt_rand(700000, 1000000));
                }
            }
        } catch (\Throwable $error) {
            \Illuminate\Support\Facades\Log::warning('tenant.connection_failed', [
                'exception_type' => class_basename($error),
                'sql_state' => $error instanceof \PDOException ? ($error->errorInfo[0] ?? null) : null,
                'driver_code' => $error instanceof \PDOException ? ($error->errorInfo[1] ?? null) : null,
                'connection_failure' => self::failureKind($error),
            ]);
            throw new TenantAccessDenied('tenant_database_unavailable', 503);
        }
    }

    public static function failureKind(\Throwable $error): string
    {
        $message = strtolower($error->getMessage());
        foreach (['no such file' => 'socket_missing', 'connection refused' => 'connection_refused', 'too many open files' => 'file_limit',
            'resource temporarily unavailable' => 'resource_limit', 'cannot assign requested address' => 'address_unavailable', 'permission denied' => 'permission_denied',
            'too many connections' => 'connection_limit', 'max_user_connections' => 'account_connection_limit'] as $needle => $code) {
            if (str_contains($message, $needle)) {
                return $code;
            }
        }

        return 'unclassified';
    }
}
