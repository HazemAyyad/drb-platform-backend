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
        return $this->execute($store, $callback, null);
    }

    /** For slug-resolved web handlers with their own session/capability authorization. */
    public function runStorefront(Store $store, Closure $callback, bool $readOnly = true): mixed
    {
        return $this->execute($store, $callback, $readOnly);
    }

    private function execute(Store $store, Closure $callback, ?bool $storefrontReadOnly): mixed
    {
        $context = app(TenantContext::class);
        $original = DB::getDefaultConnection();
        $guard = Auth::getDefaultDriver();
        $locale = app()->getLocale();
        $log = Log::sharedContext();
        if ($storefrontReadOnly === null) {
            $context->activateOperation($store);
        } else {
            $context->activateStorefront($store, $storefrontReadOnly);
        }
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
