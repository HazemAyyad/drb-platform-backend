<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\Platform\Store;
use App\Services\Storefront\PublicStoreRead;
use App\Services\Storefront\StorefrontAccess;
use App\Tenancy\StoreResolver;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Http\Request;

/** Public startup metadata remains available while customer browsing is closed. */
final class StoreStartupController extends Controller
{
    public function __invoke(Request $request, string $slug)
    {
        abort_unless(config('platform.storefront_read_enabled') && config('platform.storefront_startup_enabled'), 503);
        abort_if($request->bearerToken() || $request->allFiles() !== [], 401);
        abort_if(array_diff(array_keys($request->all()), ['store_id', 'store_uuid', 'tenant_id', 'organization_id', 'organization_uuid']), 422);
        $store = Store::where('slug', $slug)->firstOrFail();
        abort_unless($request->header('X-Store-ID') === $store->id, 403);
        foreach (['store_id' => $store->id, 'store_uuid' => $store->id, 'tenant_id' => $store->id, 'organization_id' => $store->organization_id, 'organization_uuid' => $store->organization_id] as $key => $expected) {
            abort_if($request->exists($key) && $request->input($key) !== $expected, 403);
        }
        foreach (['X-Tenant-ID' => $store->id, 'X-Organization-ID' => $store->organization_id] as $key => $expected) {
            abort_if($request->hasHeader($key) && $request->header($key) !== $expected, 403);
        }
        $android = $this->android($store);
        $base = ['schema_version' => 1, 'store' => PublicStoreRead::identity($store), 'android' => $android, 'auth_enabled' => (bool) config('platform.storefront_auth_enabled')];
        try {
            app(StoreResolver::class)->requireStore($store);
        } catch (TenantAccessDenied) {
            return response()->json($base + ['closed' => true, 'guest_browsing' => false, 'message' => (object) [], 'support_phone' => null])->header('Cache-Control', 'no-store');
        }

        return app(StorefrontAccess::class)->run($request, $slug, function ($store, $settings) use ($base) {
            $raw = (array) (($settings->public_information ?? [])['maintenance'] ?? []);
            $text = array_filter(array_intersect_key($raw, array_flip(['ar', 'en', 'he'])), fn ($value) => is_string($value) && mb_strlen($value) <= 20000);
            $phone = (string) $settings->support_phone;

            return response()->json($base + ['closed' => ! $settings->store_enabled || $settings->maintenance_mode, 'guest_browsing' => (bool) $settings->guest_browsing_enabled,
                'message' => (object) $text, 'support_phone' => preg_match('/^\+?[0-9 ()-]{6,32}$/D', $phone) ? $phone : null]);
        }, startup: true);
    }

    private function android(Store $store): array
    {
        $policies = config('platform.storefront_android_releases');
        abort_unless(is_array($policies), 503);
        $raw = $policies[$store->id] ?? null;
        if ($raw === null) {
            return ['application_id' => null, 'minimum_build' => 0, 'recommended_build' => 0, 'update_uri' => null];
        }
        abort_unless(is_array($raw) && ! array_diff(array_keys($raw), ['application_id', 'minimum_build', 'recommended_build']) &&
            is_string($raw['application_id'] ?? null) && preg_match('/^[a-z][a-z0-9]*(\.[a-z][a-z0-9]*){2,}$/D', $raw['application_id']) && strlen($raw['application_id']) <= 180 &&
            is_int($raw['minimum_build'] ?? null) && is_int($raw['recommended_build'] ?? null) && $raw['minimum_build'] >= 0 && $raw['recommended_build'] >= $raw['minimum_build'] && $raw['recommended_build'] <= 2100000000, 503);

        return $raw + ['update_uri' => 'https://play.google.com/store/apps/details?id='.$raw['application_id']];
    }
}
