<?php

namespace App\Tenancy;

use Illuminate\Cache\Repository;
use LogicException;

class TenantCacheRepository extends Repository
{
    public function flexible($key, $ttl, $callback, $lock = null, $alwaysDefer = false)
    {
        if (config('platform.mode') === 'platform') {
            throw new LogicException('Deferred cache refresh requires an explicit tenant job context.');
        }

        return parent::flexible($key, $ttl, $callback, $lock, $alwaysDefer);
    }
}
