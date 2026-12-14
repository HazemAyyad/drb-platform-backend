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
                    // Spread reconnects across the host's per-second admission window.
                    usleep($attempt === 0 ? mt_rand(150000, 350000) : mt_rand(700000, 1000000));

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
