<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\API\Store\StoreHomeController;
use App\Http\Controllers\API\Store\StoreItemsController;
use App\Models\OnlineStore\OnlineStoreCategory;
use App\Models\OnlineStore\OnlineStorePromotion;
use App\Models\Platform\Store;
use App\Services\OnlineStore\BannerService;
use App\Services\OnlineStore\OnlineStoreSettingsService;
use App\Services\OnlineStore\StoreCatalogQuery;
use App\Services\OnlineStore\StorefrontCatalogService;
use App\Services\OnlineStore\StorefrontReadBatch;
use App\Services\Platform\Branding;
use App\Services\Platform\ImportedMedia;
use App\Services\Storefront\PublicStoreProduct;
use App\Services\Storefront\PublicStoreRead;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class PublicStoreController extends StoreItemsController
{
    public function bootstrap(Request $request, string $slug, PublicStoreRead $read)
    {
        return $read->run($request, $slug, function ($store, $settings) {
            return response()->json(['schema_version' => 1, 'store' => PublicStoreRead::identity($store),
                'branding' => app(Branding::class)->payload($store),
                'settings' => ['languages' => $settings->enabled_languages, 'support_phone' => $settings->support_phone],
                // Catalog availability is distinct from transactional readiness.
                'capabilities' => ['catalog' => true, 'information' => (bool) config('platform.storefront_information_enabled'), 'notifications' => (bool) config('platform.storefront_auth_enabled') && (bool) config('platform.storefront_notifications_enabled'), 'account_actions' => (bool) config('platform.storefront_auth_enabled') && (bool) config('platform.storefront_account_enabled'), 'home' => (bool) config('platform.storefront_home_enabled'), 'engagement' => (bool) config('platform.storefront_home_enabled') && (bool) config('platform.storefront_engagement_enabled'), 'product_reviews' => (bool) config('platform.storefront_reviews_enabled'), 'related_products' => (bool) config('platform.storefront_related_enabled'), 'customer_auth' => (bool) config('platform.storefront_auth_enabled'),
                    'cart' => $collections = (bool) config('platform.storefront_auth_enabled') && (bool) config('platform.storefront_collections_enabled'),
                    'account_catalog' => (bool) config('platform.storefront_auth_enabled') && ((bool) config('platform.storefront_wholesale_enabled') || ! $settings->guest_browsing_enabled),
                    'guest_browsing' => (bool) $settings->guest_browsing_enabled,
                    'favorites' => $collections, 'orders' => $orders = (bool) config('platform.storefront_auth_enabled') && (bool) config('platform.storefront_orders_enabled'),
                    'checkout' => $checkout = $orders && $collections && (bool) config('platform.storefront_checkout_enabled') && $settings->checkout_enabled && $settings->cod_enabled && $store->currency === 'ILS',
                    'support' => (bool) config('platform.storefront_auth_enabled') && (bool) config('platform.storefront_support_enabled'),
                    'private_images' => (bool) config('platform.storefront_auth_enabled') && (bool) config('platform.storefront_images_enabled'),
                    'product_video' => (bool) config('platform.storefront_video_enabled'),
                    'product_links' => $links = (bool) config('platform.storefront_links_enabled'),
                    'doctor_bike_legacy_links' => $links && config('platform.storefront_legacy_link_store_id') === $store->id,
                    'customer_profile' => $profile = (bool) config('platform.storefront_auth_enabled') && (bool) config('platform.storefront_profile_enabled'),
                    'saved_addresses' => $profile,
                    'password_recovery' => (bool) config('platform.storefront_auth_enabled') && (bool) config('platform.storefront_recovery_enabled'),
                    'coupons' => $checkout && (bool) config('platform.storefront_coupons_enabled'),
                    'order_cancellation' => $orders && (bool) config('platform.storefront_cancellation_enabled')]]);
        });
    }

    public function information(Request $request, string $slug, PublicStoreRead $read)
    {
        return $read->run($request, $slug, function ($store, $settings) {
            abort_unless(config('platform.storefront_information_enabled'), 503);

            return response()->json(['schema_version' => 1, 'store' => PublicStoreRead::identity($store)] + $this->informationPayload($store, $settings));
        });
    }

    public function informationPayload(Store $store, $settings): array
    {
        abort_unless(config('platform.storefront_information_enabled'), 503);
        $translations = static fn ($raw) => (object) array_filter(array_intersect_key((array) $raw, array_flip(['ar', 'en', 'he'])), fn ($value) => is_string($value) && mb_strlen($value) <= 20000);
        $info = (array) $settings->public_information;

        return ['pages' => [
            'about' => $translations($info['about'] ?? []), 'help' => $translations($info['help'] ?? []), 'contact' => $translations($info['contact'] ?? []), 'terms' => $translations($settings->terms_translations ?? [])],
            'phone' => preg_match('/^\+?[0-9 ()-]{6,32}$/D', (string) $settings->support_phone) ? $settings->support_phone : null,
            'whatsapp' => preg_match('/^\+?[0-9]{6,20}$/D', (string) $settings->whatsapp) ? $settings->whatsapp : null,
            'payment' => ['cod' => (bool) $settings->cod_enabled && (bool) $settings->checkout_enabled && $store->currency === 'ILS', 'cards' => false]];
    }

    public function home(Request $request, string $slug, PublicStoreRead $read, StoreCatalogQuery $query)
    {
        return $read->run($request, $slug, function (Store $store) use ($request, $query) {
            abort_unless(config('platform.storefront_home_enabled'), 503);
            abort_if(array_diff(array_keys($request->all()), ['store_id', 'store_uuid', 'tenant_id', 'organization_id', 'organization_uuid']), 422);

            return response()->json($this->homePayload($store, $query));
        });
    }

    /** Shared composition; callers must first establish a storefront boundary. */
    public function homePayload(Store $store, StoreCatalogQuery $query, string $priceContext = 'retail'): array
    {
        $dto = app(PublicStoreProduct::class);
        $home = app(StoreHomeController::class);
        $source = $home->readSections(app(BannerService::class), 30, $priceContext);
        if ($source->isEmpty()) {
            $source = $home->fallbackSections(app(BannerService::class), $priceContext);
        }
        $sections = $source->map(function ($section) use ($store, $dto, $query, $priceContext) {
            // Configuration is administrative; only renderable public fields cross the wire.
            $section = array_intersect_key($section, array_flip(['id', 'key', 'section_type', 'title_translations', 'items']));
            $section['selection_config'] = [];
            if ($section['section_type'] === 'maintenance') {
                $info = (array) app(OnlineStoreSettingsService::class)->current(create: false)?->public_information;
                $section['selection_config'] = ['body_translations' => (object) array_filter(array_intersect_key((array) ($info['service'] ?? []), array_flip(['ar', 'en', 'he'])), fn ($text) => is_string($text) && mb_strlen($text) <= 20000), 'destination' => 'contact'];
            }
            $section['title_translations'] = (object) (array) $section['title_translations'];
            $section['items'] = collect($section['items'])->take(50)->map(function ($item) use ($store, $dto, $query, $priceContext) {
                if (isset($item['listing'])) {
                    if (! ($item['listing']['available'] ?? false)) {
                        return null;
                    }

                    return ['target_type' => 'listing', 'target_id' => (int) $item['target_id'], 'listing' => $dto->row($item['listing'], $store)];
                }
                if (isset($item['category'])) {
                    $category = array_intersect_key($item['category'], array_flip(['id', 'nameAr', 'nameEng', 'nameAbree', 'imageUrl', 'isShow']));
                    $category['imageUrl'] = $dto->mediaPath($category['imageUrl'] ?? null, $store);

                    return ['target_type' => 'category', 'target_id' => (int) $item['target_id'], 'category' => $category];
                }
                if (isset($item['image_path'])) {
                    $item = array_intersect_key($item, array_flip(['id', 'image_path', 'title_translations', 'content_translations', 'action_type', 'action_target_id', 'action_url']));
                    $item['image_path'] = $dto->mediaPath($item['image_path'], $store);
                    $item['title_translations'] = (object) (array) $item['title_translations'];
                    $item['content_translations'] = (object) (array) $item['content_translations'];
                    if ($item['action_type'] === 'promotion') {
                        $promotion = OnlineStorePromotion::query()->whereKey((int) $item['action_target_id'])->where('is_active', true)
                            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now('UTC')))
                            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now('UTC')))->exists();
                        if (! $promotion) {
                            $item['action_type'] = 'none';
                        }
                    }
                    if ($item['action_type'] === 'listing') {
                        try {
                            $item['target_listing'] = $this->linkProduct($store, (int) $item['action_target_id'], $query, $priceContext);
                        } catch (HttpException $error) {
                            if ($error->getStatusCode() !== 404) {
                                throw $error;
                            }
                            $item['action_type'] = 'none';
                        }
                    }
                    if ($item['action_type'] === 'url' && (! filter_var($item['action_url'], FILTER_VALIDATE_URL)
                        || parse_url($item['action_url'], PHP_URL_SCHEME) !== 'https'
                        || parse_url($item['action_url'], PHP_URL_USER) !== null || parse_url($item['action_url'], PHP_URL_PASS) !== null)) {
                        $item['action_type'] = 'none';
                    }
                    if (! in_array($item['action_type'], ['listing', 'category', 'promotion', 'url', 'none'], true)) {
                        $item['action_type'] = 'none';
                    }
                    if ($item['action_type'] !== 'url') {
                        $item['action_url'] = null;
                    }
                    if (! in_array($item['action_type'], ['listing', 'category', 'promotion'], true)) {
                        $item['action_target_id'] = null;
                    }

                    return $item;
                }

                return null;
            })->filter()->values()->all();

            return $section;
        });

        return ['schema_version' => 1, 'store' => PublicStoreRead::identity($store), 'sections' => $sections];
    }

    public function publicCatalog(Request $request, string $slug, PublicStoreRead $read, StoreCatalogQuery $query)
    {
        return $read->run($request, $slug, function (Store $store) use ($request, $query) {
            abort_if(array_diff(array_keys($request->all()), ['promotion_id', 'q', 'category_id', 'page', 'per_page', 'minPrice', 'maxPrice', 'availableOnly', 'onSale', 'sort', 'store_id', 'store_uuid', 'tenant_id', 'organization_id', 'organization_uuid']), 422);
            abort_if($request->filled('minPrice') && $request->filled('maxPrice') && (float) $request->input('minPrice') > (float) $request->input('maxPrice'), 422);
            $body = parent::catalog($request, $query)->getData(true);
            $body['rows'] = array_map(fn ($row) => app(PublicStoreProduct::class)->row($row, $store), $body['rows']);

            return response()->json(['schema_version' => 1, 'store' => PublicStoreRead::identity($store)] + $body);
        });
    }

    public function categories(Request $request, string $slug, PublicStoreRead $read)
    {
        return $read->run($request, $slug, function (Store $store) {
            return response()->json(['schema_version' => 1, 'store' => PublicStoreRead::identity($store)] + $this->categoriesPayload($store));
        });
    }

    public function categoriesPayload(Store $store): array
    {
        $categories = OnlineStoreCategory::where('is_active', true)->orderBy('sort_order')->orderBy('id')->limit(501)->get()->keyBy('id');
        abort_if($categories->count() > 500, 503);
        // An active child of a hidden/missing parent must not expose that
        // parent's identity. Reject cyclic/over-deep branches as a whole.
        $rows = $categories->filter(function ($row) use ($categories) {
            $seen = [];
            while ($row !== null) {
                if (isset($seen[$row->id]) || count($seen) >= 32) {
                    return false;
                }
                $seen[$row->id] = true;
                if ($row->parent_id === null) {
                    return true;
                }
                $row = $categories->get($row->parent_id);
            }

            return false;
        })->map(fn ($row) => ['id' => (int) $row->id, 'parent_id' => $row->parent_id === null ? null : (int) $row->parent_id,
            'names' => (object) $row->name_translations, 'image' => app(PublicStoreProduct::class)->mediaPath($row->image_path, $store)])->values();

        return ['categories' => $rows];
    }

    public function product(Request $request, string $slug, string $listing, PublicStoreRead $read, StoreCatalogQuery $query)
    {
        return $read->run($request, $slug, function ($store) use ($request, $listing, $query) {
            $this->linkFields($request);

            return response()->json(['schema_version' => 1, 'store' => PublicStoreRead::identity($store),
                'item' => $this->linkProduct($store, (int) $listing, $query)]);
        });
    }

    public function catalogProduct(Request $request, string $slug, string $listing, PublicStoreRead $read, StoreCatalogQuery $query)
    {
        return $read->run($request, $slug, function ($store) use ($request, $listing, $query) {
            abort_if(array_diff(array_keys($request->all()), ['store_id', 'store_uuid', 'tenant_id', 'organization_id', 'organization_uuid']), 422);

            return response()->json(['schema_version' => 1, 'store' => PublicStoreRead::identity($store), 'item' => $this->linkProduct($store, (int) $listing, $query)]);
        });
    }

    public function related(Request $request, string $slug, string $listing, PublicStoreRead $read, StoreCatalogQuery $query)
    {
        return $read->run($request, $slug, function (Store $store) use ($request, $listing, $query) {
            abort_unless(config('platform.storefront_related_enabled'), 503);
            abort_if(array_diff(array_keys($request->all()), ['store_id', 'store_uuid', 'tenant_id', 'organization_id', 'organization_uuid']), 422);
            $source = $this->linkProduct($store, (int) $listing, $query);
            abort_unless(collect($source['storefrontMedia'])->where('is_main', true)->count() === 1, 404);
            // Like the original first-category lookup: direct active storefront
            // membership, never warehouse/legacy subcategory IDs or descendants.
            $category = OnlineStoreCategory::query()->where('is_active', true)
                ->whereIn('id', DB::table('online_store_category_listing')
                    ->where('online_store_listing_id', (int) $listing)->select('online_store_category_id'))
                ->orderBy('sort_order')->orderBy('id')->value('id');
            $rows = collect();
            if ($category !== null) {
                $candidates = $query->page($query->build(['category_id' => $category])
                    ->where('online_store_listings.product_id', '<>', $source['productId']), [], 1, 12);
                $batch = app(StorefrontReadBatch::class);
                $batch->prepare($candidates);
                try {
                    $rows = $candidates->filter(fn ($item) => app(StorefrontCatalogService::class)->isEligible($item))
                        ->map(fn ($item) => app(PublicStoreProduct::class)->row($this->storefrontListingPayload($item), $store))
                        ->filter(fn ($item) => collect($item['storefrontMedia'])->where('is_main', true)->count() === 1)
                        ->unique('productId')->values();
                } finally {
                    $batch->clear();
                }
            }

            return response()->json(['schema_version' => 1, 'store' => PublicStoreRead::identity($store),
                'source_listing_id' => (int) $listing, 'source_product_id' => $source['productId'],
                'category_id' => $category === null ? null : (int) $category, 'rows' => $rows]);
        });
    }

    public function legacyProduct(Request $request, string $slug, string $product, PublicStoreRead $read, StoreCatalogQuery $query)
    {
        return $read->run($request, $slug, function ($store) use ($request, $product, $query) {
            $this->linkFields($request);
            abort_unless(config('platform.storefront_legacy_link_store_id') === $store->id, 404);
            $rows = $query->page($query->build([])->where('online_store_listings.product_id', (int) $product), [], 1, 2);
            // A legacy product maps only when one eligible listing is unambiguous.
            abort_unless($rows->count() === 1, 404);

            return response()->json(['schema_version' => 1, 'store' => PublicStoreRead::identity($store),
                'legacy_product_id' => (int) $product, 'item' => $this->linkProduct($store, (int) $rows->first()->id, $query)]);
        });
    }

    public function productLanding(Request $request, string $slug, string $listing, PublicStoreRead $read, StoreCatalogQuery $query)
    {
        abort_unless(config('platform.mode') === 'platform', 404);
        $id = $request->query('store_id');
        abort_unless(is_string($id) && preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $id), 404);
        // Browsers cannot provide the app header. The immutable UUID must be in
        // the link and still be verified against the slug by StorefrontAccess.
        $bound = $request->duplicate();
        if ($bound->hasHeader('X-Store-ID')) {
            abort_unless($bound->header('X-Store-ID') === $id, 403);
        }
        $bound->headers->set('X-Store-ID', $id);

        return $read->run($bound, $slug, function ($store) use ($bound, $listing, $query) {
            $this->linkFields($bound);
            $item = $this->linkProduct($store, (int) $listing, $query);
            $variantPrices = collect($item['itemSizes'])->flatMap(fn ($size) => $size['itemSizeColor'])->pluck('normailPrice')
                ->filter(fn ($price) => is_numeric($price) && $price >= 0);

            return response()->view('platform.product-link', ['storeBrand' => app(Branding::class)->payload($store),
                'currency' => $store->currency, 'item' => $item, 'displayPrice' => $variantPrices->isEmpty() ? $item['normailPrice'] : $variantPrices->min()])
                ->header('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'")
                ->header('Referrer-Policy', 'no-referrer')->header('X-Content-Type-Options', 'nosniff');
        });
    }

    private function linkFields(Request $request): void
    {
        abort_unless(config('platform.storefront_links_enabled'), 503);
        if (array_diff(array_keys($request->all()), ['store_id', 'store_uuid', 'tenant_id', 'organization_id', 'organization_uuid'])) {
            abort(422, 'Unsupported public product fields.');
        }
    }

    public function linkProduct(Store $store, int $id, StoreCatalogQuery $query, string $priceContext = 'retail'): array
    {
        $rows = $query->page($query->build([], $priceContext)->where('online_store_listings.id', $id), [], 1, 1);
        $listing = $rows->first();
        abort_unless($listing, 404);
        $batch = app(StorefrontReadBatch::class);
        $batch->prepare($rows);
        try {
            abort_unless(app(StorefrontCatalogService::class)->isEligible($listing), 404);

            return app(PublicStoreProduct::class)->row($this->storefrontListingPayload($listing, $priceContext), $store);
        } finally {
            $batch->clear();
        }
    }

    public function media(Request $request, string $slug, string $path, PublicStoreRead $read)
    {
        return $read->run($request, $slug, function (Store $store) use ($path) {
            $video = str_ends_with($path, '.mp4');
            $svg = preg_match('~^imported/[a-f0-9]{64}\.svg$~D', $path) === 1;
            abort_if(str_contains($path, '..') || ! $svg && ! preg_match('~^[a-zA-Z0-9/_.-]+\.(?:jpg|jpeg|png|webp|gif|mp4)$~D', $path), 404);
            abort_if($video && ! config('platform.storefront_video_enabled'), 404);
            $configured = config('tenant_operations.files_root');
            abort_unless(is_string($configured) && $configured !== '', 404);
            $base = realpath($configured);
            abort_unless($base, 404);
            $component = $configured;
            while ($component !== dirname($component)) {
                abort_if(is_link($component), 404);
                $component = dirname($component);
            }
            $root = $base;
            // Do not create directories or follow a redirected tenant namespace.
            foreach (['tenants', $store->id, 'public'] as $segment) {
                $candidate = $root.'/'.$segment;
                abort_if(is_link($candidate), 404);
                $resolved = realpath($candidate);
                abort_unless($resolved && self::pathKey($resolved) === self::pathKey($candidate), 404);
                $root = $resolved;
            }
            $component = $root;
            foreach (explode('/', $path) as $segment) {
                abort_if($segment === '' || $segment === '.', 404);
                $component .= '/'.$segment;
                abort_if(is_link($component), 404);
            }
            $file = $root ? realpath($root.'/'.$path) : false;
            abort_unless($root && $file && is_file($file)
                && str_starts_with(self::pathKey($file), self::pathKey($root).'/'), 404);
            $mime = mime_content_type($file);
            if ($svg) {
                abort_unless($mime === 'image/svg+xml', 404);
                $approved = app(ImportedMedia::class)->path('ImportedAssets/'.basename($path));
                abort_unless(self::pathKey($approved) === self::pathKey($file), 404);

                return response()->file($file, ['Content-Type' => 'image/svg+xml', 'X-Content-Type-Options' => 'nosniff',
                    'Content-Security-Policy' => "sandbox; default-src 'none'; style-src 'unsafe-inline'",
                    'Content-Disposition' => 'attachment; filename="'.basename($path).'"']);
            }
            $limit = $video ? 52428800 : 5242880;
            if (! $video && filesize($file) > $limit && preg_match('~^product-images/([a-f0-9]{64}\.(?:jpg|jpeg|png|webp|gif))$~D', $path, $owned)) {
                $approved = app(\App\Services\Platform\PublicProductImages::class)->path('PublicProductImages/product-images_'.$owned[1]);
                abort_unless(self::pathKey($approved) === self::pathKey($file), 404);
                $limit = 10485760;
            }
            // Preserve original snapshot images without broadening ordinary uploads.
            if (! $video && filesize($file) > $limit && preg_match('~^imported/[a-f0-9]{64}\.(?:jpg|jpeg|png|webp|gif)$~D', $path)) {
                $approved = app(ImportedMedia::class)->path('ImportedAssets/'.basename($path));
                abort_unless(self::pathKey($approved) === self::pathKey($file), 404);
                $limit = 10485760;
            }
            abort_unless(filesize($file) > 0 && filesize($file) <= $limit
                && in_array($mime, $video ? ['video/mp4'] : ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], true), 404);

            return response()->file($file, ['Content-Type' => $mime, 'X-Content-Type-Options' => 'nosniff']);
        });
    }

    private static function pathKey(string $path): string
    {
        $path = str_replace('\\', '/', $path);

        return PHP_OS_FAMILY === 'Windows' ? strtolower($path) : $path;
    }
}
