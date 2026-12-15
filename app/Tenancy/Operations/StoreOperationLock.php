<?php

namespace App\Tenancy\Operations;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class StoreOperationLock
{
    public function run(string $storeId, Closure $callback, int $waitSeconds = 0): mixed
    {
        $release = $this->acquire($storeId, $waitSeconds);
        try {
            return $callback();
        } finally {
            $release();
        }
    }

    public function acquire(string $storeId, int $waitSeconds = 0): Closure
    {
        if (! Str::isUuid($storeId) || $waitSeconds < 0 || $waitSeconds > 5) {
            throw new OperationFailed('invalid_store_identifier');
        }
        $connection = DB::connection('platform');
        $key = 'retail-store:'.strtolower($storeId);
        if ($connection->getDriverName() === 'mysql') {
            if ((int) $connection->selectOne('SELECT GET_LOCK(?, ?) AS acquired', [$key, $waitSeconds])->acquired !== 1) {
                throw new OperationFailed('store_operation_busy');
            }

            return function () use ($connection, $key): void {
                $connection->selectOne('SELECT RELEASE_LOCK(?) AS released', [$key]);
            };
        }
        if (! app()->environment('testing')) {
            throw new OperationFailed('mysql_operation_lock_required');
        }
        $path = storage_path('framework/cache/store-lock-'.strtolower($storeId));
        $handle = fopen($path, 'c');
        if (! $handle || ! flock($handle, LOCK_EX | LOCK_NB)) {
            if ($handle) {
                fclose($handle);
            }
            throw new OperationFailed('store_operation_busy');
        }

        return function () use ($handle): void {
            flock($handle, LOCK_UN);
            fclose($handle);
        };
    }
}
