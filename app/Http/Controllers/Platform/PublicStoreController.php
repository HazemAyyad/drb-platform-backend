<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\API\Store\StoreItemsController;
use App\Models\OnlineStore\OnlineStoreCategory;
use App\Models\Platform\Store;
use App\Services\OnlineStore\StoreCatalogQuery;
use App\Services\Platform\Branding;
use App\Services\Storefront\PublicStoreProduct;
use App\Services\Storefront\PublicStoreRead;
use Illuminate\Http\Request;

final class PublicStoreController extends StoreItemsController
{
    public function bootstrap(Request $request, string $slug, PublicStoreRead $read)
    {
        return $read->run($request, $slug, function ($store, $settings) {
            return response()->json(['schema_version' => 1, 'store' => PublicStoreRead::identity($store),
                'branding' => app(Branding::class)->payload($store),
                'settings' => ['languages' => $settings->enabled_languages, 'support_phone' => $settings->support_phone],
                // Catalog availability is distinct from transactional readiness.
                'capabilities' => ['catalog' => true, 'customer_auth' => (bool) config('platform.storefront_auth_enabled'),
                    'cart' => $collections = (bool) config('platform.storefront_auth_enabled') && (bool) config('platform.storefront_collections_enabled'),
                    'favorites' => $collections, 'orders' => $orders = (bool) config('platform.storefront_auth_enabled') && (bool) config('platform.storefront_orders_enabled'),
                    'checkout' => $orders && $collections && (bool) config('platform.storefront_checkout_enabled') && $settings->checkout_enabled && $settings->cod_enabled && $store->currency === 'ILS',
                    'support' => (bool) config('platform.storefront_auth_enabled') && (bool) config('platform.storefront_support_enabled')]]);
        });
    }

    public function publicCatalog(Request $request, string $slug, PublicStoreRead $read, StoreCatalogQuery $query)
    {
        return $read->run($request, $slug, function (Store $store) use ($request, $query) {
            $body = parent::catalog($request, $query)->getData(true);
            $body['rows'] = array_map(fn ($row) => app(PublicStoreProduct::class)->row($row, $store), $body['rows']);

            return response()->json(['schema_version' => 1, 'store' => PublicStoreRead::identity($store)] + $body);
        });
    }

    public function categories(Request $request, string $slug, PublicStoreRead $read)
    {
        return $read->run($request, $slug, function (Store $store) {
            $rows = OnlineStoreCategory::where('is_active', true)->orderBy('sort_order')->orderBy('id')
                ->limit(500)->get()->map(fn ($row) => ['id' => $row->id, 'parent_id' => $row->parent_id,
                    'names' => $row->name_translations]);

            return response()->json(['schema_version' => 1, 'store' => PublicStoreRead::identity($store), 'categories' => $rows]);
        });
    }

    public function media(Request $request, string $slug, string $path, PublicStoreRead $read)
    {
        return $read->run($request, $slug, function (Store $store) use ($path) {
            abort_if(str_contains($path, '..') || ! preg_match('~^[a-zA-Z0-9/_.-]+\.(?:jpg|jpeg|png|webp|gif)$~D', $path), 404);
            $configured = config('tenant_operations.files_root');
            abort_unless(is_string($configured) && $configured !== '', 404);
            $base = realpath($configured);
            abort_unless($base, 404);
            $root = $base;
            // Do not create directories or follow a redirected tenant namespace.
            foreach (['tenants', $store->id, 'public'] as $segment) {
                $candidate = $root.'/'.$segment;
                abort_if(is_link($candidate), 404);
                $resolved = realpath($candidate);
                abort_unless($resolved && self::pathKey($resolved) === self::pathKey($candidate), 404);
                $root = $resolved;
            }
            $file = $root ? realpath($root.'/'.$path) : false;
            abort_unless($root && $file && is_file($file)
                && str_starts_with(self::pathKey($file), self::pathKey($root).'/'), 404);
            $mime = mime_content_type($file);
            abort_unless(filesize($file) <= 5242880 && in_array($mime, ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], true), 404);

            return response()->file($file, ['Content-Type' => $mime, 'X-Content-Type-Options' => 'nosniff']);
        });
    }

    private static function pathKey(string $path): string
    {
        $path = str_replace('\\', '/', $path);

        return PHP_OS_FAMILY === 'Windows' ? strtolower($path) : $path;
    }
}
