<?php

namespace App\Services\Storefront;

use App\Models\Platform\Store;
use App\Services\OnlineStore\OnlineStoreSettingsService;
use App\Services\OnlineStore\StorefrontReadBatch;
use App\Services\OnlineStore\StorefrontSalePolicy;
use App\Tenancy\Operations\StoreOperationLock;
use App\Tenancy\Operations\OperationFailed;
use App\Tenancy\StoreResolver;
use App\Tenancy\TenantAccessDenied;
use App\Tenancy\TenantConnectionManager;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Shared isolation boundary; customer writes are an explicit audited surface. */
final class StorefrontAccess
{
    public function run(Request $request, string $slug, Closure $callback, bool $customer = false, bool $write = false, bool $imageUpload = false, bool $startup = false, bool $engagement = false)
    {
        app(CustomerAccountContext::class)->clear();
        app(StorefrontSalePolicy::class)->clear();
        if ($startup && ($customer || $write || ! $request->isMethod('get') || $request->path() !== 'api/platform/public/stores/'.$slug.'/startup')) {
            throw new \LogicException('Startup metadata only.');
        }
        $engagementRoute = $engagement && in_array($request->method(), ['GET', 'POST'], true)
            && preg_match('~^api/platform/'.($customer ? 'customer' : 'public').'/stores/[a-z0-9][a-z0-9-]{0,79}/engagement$~D', $request->path());
        if ($engagement && ! $engagementRoute) {
            throw new \LogicException('Engagement route only.');
        }
        if ($write && ! $customer && ! $engagementRoute) {
            throw new \LogicException('Guest catalog writes are forbidden.');
        }
        if (! config('platform.storefront_read_enabled') || ($customer && ! config('platform.storefront_auth_enabled'))) {
            throw new TenantAccessDenied('storefront_read_unavailable', 503);
        }
        $imageRoute = $imageUpload && $customer && $write && $request->isMethod('post') &&
            preg_match('~^api/platform/customer/stores/[a-z0-9][a-z0-9-]{0,79}/(?:profile/avatar|support/(?:[1-9][0-9]{0,18}/)?images)$~D', $request->path());
        $allowedImage = $imageRoute && ($request->allFiles() === [] || array_keys($request->allFiles()) === ['image'] && $request->file('image') instanceof UploadedFile);
        if ($imageUpload && ! $allowedImage) {
            throw new TenantAccessDenied('customer_image_shape_invalid', 422);
        }
        if ((! $customer && $request->bearerToken()) || $request->allFiles() !== [] && ! $allowedImage) {
            throw new TenantAccessDenied('guest_catalog_only', 401);
        }
        $store = Store::where('slug', $slug)->first();
        if (! $store) {
            throw new TenantAccessDenied('store_not_found', 404);
        }
        if ($request->header('X-Store-ID') !== $store->id) {
            throw new TenantAccessDenied('store_selector_mismatch');
        }
        foreach (['store_id' => $store->id, 'store_uuid' => $store->id, 'tenant_id' => $store->id,
            'organization_id' => $store->organization_id, 'organization_uuid' => $store->organization_id] as $key => $expected) {
            if ($request->exists($key) && $request->input($key) !== $expected) {
                throw new TenantAccessDenied('store_selector_mismatch');
            }
        }
        foreach (['X-Tenant-ID' => $store->id, 'X-Organization-ID' => $store->organization_id] as $key => $expected) {
            if ($request->hasHeader($key) && $request->header($key) !== $expected) {
                throw new TenantAccessDenied('store_selector_mismatch');
            }
        }
        if (app(TenantContext::class)->active()) {
            throw new \LogicException('A storefront read requires a clean context.');
        }
        try {
            // Opening the storefront loads catalog, categories and home together.
            // Serialize these short requests instead of failing sibling reads;
            // infrastructure operations keep the lock's fail-fast default.
            $release = app(StoreOperationLock::class)->acquire($store->id, waitSeconds: 5);
        } catch (OperationFailed) {
            throw new TenantAccessDenied('storefront_operation_busy', 409);
        }
        $context = app(TenantContext::class);
        $default = DB::getDefaultConnection();
        $guard = Auth::getDefaultDriver();
        $locale = app()->getLocale();
        $log = Log::sharedContext();
        $connection = null;
        try {
            $store->refresh();
            app(StoreResolver::class)->requireStore($store);
            $context->activateStorefront($store, readOnly: ! $write);
            Auth::forgetGuards();
            Log::shareContext(['store_uuid' => $store->id, 'organization_uuid' => $store->organization_id]);
            app(TenantConnectionManager::class)->connect($context);
            $connection = DB::connection();
            // Database-level enforcement supplements the guarded SQL boundary.
            $pdo = $connection->getPdo();
            if (! $write) {
                if ($connection->getDriverName() === 'sqlite') {
                    $pdo->exec('PRAGMA query_only = ON');
                } else {
                    $pdo->exec('SET TRANSACTION READ ONLY');
                }
            }
            $connection->beginTransaction();
            $service = app(OnlineStoreSettingsService::class);
            $settings = $service->current(create: false);
            if (! $settings) {
                throw new TenantAccessDenied('storefront_settings_unavailable', 503);
            }
            $state = $service->operatingState($settings, authenticated: $customer);
            $loginMetadata = ! $customer && ! $write && config('platform.storefront_auth_enabled') &&
                $request->isMethod('get') && $request->path() === 'api/platform/public/stores/'.$slug.'/bootstrap' &&
                in_array($state['state'], ['open', 'browse_only'], true);
            if (! $state['browsing_allowed'] && ! $startup && ! $loginMetadata) {
                throw new TenantAccessDenied('storefront_browsing_unavailable');
            }

            $response = $callback($store, $settings);
            if ($write) {
                $connection->commit();
            }
            $response->headers->set('Cache-Control', 'no-store');

            return $response;
        } finally {
            app(CustomerAccountContext::class)->clear();
            app(StorefrontSalePolicy::class)->clear();
            app(StorefrontReadBatch::class)->clear();
            try {
                if ($connection && $connection->transactionLevel()) {
                    $connection->rollBack();
                }
            } catch (\Throwable $error) {
                Log::warning('storefront.rollback_failed', ['exception_type' => class_basename($error)]);
            }
            if ($context->active()) {
                $name = $context->connectionName();
                DB::purge($name);
                $connections = config('database.connections');
                unset($connections[$name]);
                config()->set('database.connections', $connections);
                $context->clear();
            }
            DB::setDefaultConnection($default);
            Auth::forgetGuards()->shouldUse($guard);
            app()->setLocale($locale);
            Log::withoutContext(['store_uuid', 'organization_uuid'])->flushSharedContext()->shareContext($log);
            $release();
        }
    }
}
