<?php

namespace App\Providers;

use App\Services\Platform\PlatformApiContext;
use App\Tenancy\GuardedDatabaseManager;
use App\Tenancy\TenantCacheManager;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\ServiceProvider;

class TenantRuntimeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(TenantContext::class);
        $this->app->scoped(PlatformApiContext::class);
        $this->app->singleton('db', fn ($app) => new GuardedDatabaseManager($app, $app['db.factory']));
        // CacheServiceProvider is deferred: an eager singleton binding would
        // be overwritten when Laravel first resolves its rate limiter.
        $this->app->extend('cache', fn ($manager, $app) => new TenantCacheManager($app));
        $this->app->extend('cache.store', fn ($repository, $app) => $app['cache']->driver());
    }

    public function boot(): void
    {
        Auth::viaRequest('tenant-runtime', fn () => null);
        config()->set('auth.guards.platform-api', ['driver' => 'tenant-runtime']);
        if (config('platform.mode') === 'platform') {
            config()->set('auth.guards.sanctum.driver', 'tenant-runtime');
        }
    }
}
