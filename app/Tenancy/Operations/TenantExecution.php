<?php

namespace App\Tenancy\Operations;

use App\Models\Platform\Store;
use App\Tenancy\TenantConnectionManager;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class TenantExecution
{
    public function run(Store $store, Closure $callback): mixed
    {
        $context = app(TenantContext::class);
        $original = DB::getDefaultConnection();
        $guard = Auth::getDefaultDriver();
        $locale = app()->getLocale();
        $log = Log::sharedContext();
        $context->activateOperation($store);
        try {
            Auth::forgetGuards();
            Log::shareContext(['store_uuid' => $store->id, 'organization_uuid' => $store->organization_id]);
            app(TenantConnectionManager::class)->connect($context);

            return $callback(DB::connection());
        } finally {
            $name = $context->connectionName();
            DB::purge($name);
            $connections = config('database.connections');
            unset($connections[$name]);
            config()->set('database.connections', $connections);
            DB::setDefaultConnection($original);
            $context->clear();
            Auth::forgetGuards()->shouldUse($guard);
            app()->setLocale($locale);
            Log::withoutContext(['store_uuid', 'organization_uuid'])->flushSharedContext()->shareContext($log);
        }
    }
}
