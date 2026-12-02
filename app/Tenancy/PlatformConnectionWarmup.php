<?php

namespace App\Tenancy;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Establish central PDO before authentication SQL or an advisory lock starts. */
final class PlatformConnectionWarmup
{
    public function connect(): void
    {
        for ($attempt = 0; ; $attempt++) {
            $connection = DB::connection('platform');
            try {
                $connection->getPdo();

                return;
            } catch (\PDOException $error) {
                if ((int) ($error->errorInfo[1] ?? 0) === 2002 && $attempt < 2
                    && $connection->transactionLevel() === 0 && ! app(TenantContext::class)->active()) {
                    DB::purge('platform');
                    usleep($attempt === 0 ? 100000 : 250000);

                    continue;
                }
                Log::warning('platform.connection_failed', ['exception_type' => class_basename($error),
                    'sql_state' => $error->errorInfo[0] ?? null, 'driver_code' => $error->errorInfo[1] ?? null,
                    'connection_failure' => TenantConnectionManager::failureKind($error)]);
                throw new TenantAccessDenied('platform_database_unavailable', 503);
            }
        }
    }
}
