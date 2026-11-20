<?php

namespace App\Tenancy;

use Illuminate\Cache\CacheManager;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Support\Arr;

class TenantCacheManager extends CacheManager
{
    public function repository(Store $store, array $config = [])
    {
        if (! $store instanceof TenantCacheStore) {
            $store = new TenantCacheStore($store, fn () => $this->app->make(TenantContext::class));
        }

        $repository = new TenantCacheRepository($store, Arr::only($config, ['store']));
        if ($config['events'] ?? true) {
            $this->setEventDispatcher($repository);
        }

        return $repository;
    }

    public function memo($driver = null)
    {
        if ($this->app['config']->get('platform.mode') === 'platform') {
            throw new \LogicException('Unscoped memoized cache is not available in platform mode.');
        }

        return parent::memo($driver);
    }
}
