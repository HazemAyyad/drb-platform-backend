<?php

namespace App\Tenancy\Runtime;

use App\Models\Platform\Store;
use App\Tenancy\Operations\OperationFailed;
use App\Tenancy\Operations\TenantExecution;
use App\Tenancy\Operations\TenantFiles;
use Closure;
use Illuminate\Support\Facades\Storage;

final class RuntimeScope
{
    /** The central queue connection never changes; only the selected tenant DB does. */
    public function run(Store $store, Closure $callback): mixed
    {
        $paths = ['app.timezone', 'filesystems.disks.local', 'filesystems.disks.public'];
        $before = [];
        foreach ($paths as $key) {
            $before[$key] = config($key);
        }
        $timezone = date_default_timezone_get();
        $private = app(TenantFiles::class)->namespace($store->id);
        try {
            config()->set('app.timezone', $store->timezone);
            date_default_timezone_set($store->timezone);
            // Legacy URL generation may not publish files until a scoped media endpoint exists.
            config()->set('filesystems.disks.local', ['driver' => 'local', 'root' => $private.'/private', 'throw' => true]);
            config()->set('filesystems.disks.public', ['driver' => 'local', 'root' => $private.'/public', 'visibility' => 'private', 'throw' => true]);
            Storage::forgetDisk(['local', 'public']);

            return app(TenantExecution::class)->run($store, function ($connection) use ($callback, $store) {
                $identity = $connection->table('_retail_platform_identity')->get();
                if ($identity->count() !== 1 || ($identity[0]->store_uuid ?? null) !== $store->id) {
                    throw new OperationFailed('runtime_database_identity_mismatch');
                }

                return $callback($connection);
            });
        } finally {
            Storage::forgetDisk(['local', 'public']);
            foreach ($before as $key => $value) {
                config()->set($key, $value);
            }
            date_default_timezone_set($timezone);
        }
    }
}
