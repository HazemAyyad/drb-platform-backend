<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\API\Store\StoreItemsController;
use App\Models\OnlineStore\OnlineStoreCategory;
use App\Services\OnlineStore\StoreCatalogQuery;
use App\Services\OnlineStore\StorefrontCatalogService;
use App\Services\OnlineStore\StorefrontReadBatch;
use App\Services\Storefront\CustomerAccountContext;
use App\Services\Storefront\CustomerSessions;
use App\Services\Storefront\PublicStoreProduct;
use App\Services\Storefront\PublicStoreRead;
use App\Services\Storefront\StorefrontAccess;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Account-specific prices share the original catalog and pricing authorities. */
final class CustomerCatalogController extends StoreItemsController
{
    public function categoriesRead(Request $request, string $slug, StoreCatalogQuery $query)
    {
        return $this->handle($request, $slug, 'categories', $query);
    }

    public function informationRead(Request $request, string $slug, StoreCatalogQuery $query)
    {
        return $this->handle($request, $slug, 'information', $query);
    }

    public function catalogRead(Request $request, string $slug, StoreCatalogQuery $query)
    {
        return $this->handle($request, $slug, 'catalog', $query);
    }

    public function homeRead(Request $request, string $slug, StoreCatalogQuery $query)
    {
        return $this->handle($request, $slug, 'home', $query);
    }

    public function productRead(Request $request, string $slug, string $resource, StoreCatalogQuery $query)
    {
        return $this->handle($request, $slug, 'products/'.$resource, $query);
    }

    public function handle(Request $request, string $slug, string $resource, StoreCatalogQuery $query)
    {
        if (! CustomerSessions::tokenMatches((string) $request->bearerToken(), (string) $request->header('X-Store-ID'))) {
            throw new TenantAccessDenied('customer_session_invalid', 401);
        }

        return app(StorefrontAccess::class)->run($request, $slug, function ($store, $settings) use ($request, $resource, $query) {
            abort_unless(config('platform.storefront_wholesale_enabled') || ! $settings->guest_browsing_enabled, 503);
            $current = app(CustomerSessions::class)->current($request, $store);
            $priceContext = app(CustomerAccountContext::class)->priceContext();
            $public = app(PublicStoreController::class);
            if ($resource === 'catalog') {
                abort_if(array_diff(array_keys($request->all()), ['promotion_id', 'q', 'category_id', 'page', 'per_page', 'minPrice', 'maxPrice', 'availableOnly', 'onSale', 'sort', 'store_id', 'store_uuid', 'tenant_id', 'organization_id', 'organization_uuid']), 422);
                abort_if($request->filled('minPrice') && $request->filled('maxPrice') && (float) $request->input('minPrice') > (float) $request->input('maxPrice'), 422);
                $body = parent::catalog($request, $query, $priceContext)->getData(true);
                $body['rows'] = array_map(fn ($row) => app(PublicStoreProduct::class)->row($row, $store), $body['rows']);
            } else {
                abort_if(array_diff(array_keys($request->all()), ['store_id', 'store_uuid', 'tenant_id', 'organization_id', 'organization_uuid']), 422);
                if ($resource === 'categories') {
                    $body = $public->categoriesPayload($store);
                } elseif ($resource === 'information') {
                    $body = $public->informationPayload($store, $settings);
                } elseif ($resource === 'home') {
                    abort_unless(config('platform.storefront_home_enabled'), 503);
                    $body = $public->homePayload($store, $query, $priceContext);
                } else {
                    abort_unless(preg_match('~^products/([1-9][0-9]{0,15})(/related)?$~D', $resource, $match), 404);
                    $id = (int) $match[1];
                    $source = $public->linkProduct($store, $id, $query, $priceContext);
                    abort_unless(collect($source['storefrontMedia'])->where('is_main', true)->count() === 1, 404);
                    $body = ['item' => $source];
                    if (isset($match[2])) {
                        abort_unless(config('platform.storefront_related_enabled'), 503);
                        $category = OnlineStoreCategory::where('is_active', true)->whereIn('id', DB::table('online_store_category_listing')
                            ->where('online_store_listing_id', $id)->select('online_store_category_id'))->orderBy('sort_order')->orderBy('id')->value('id');
                        $rows = collect();
                        if ($category !== null) {
                            $candidates = $query->page($query->build(['category_id' => $category], $priceContext)
                                ->where('online_store_listings.product_id', '<>', $source['productId']), [], 1, 12);
                            $batch = app(StorefrontReadBatch::class);
                            $batch->prepare($candidates);
                            try {
                                $rows = $candidates->filter(fn ($listing) => app(StorefrontCatalogService::class)->isEligible($listing))
                                    ->map(fn ($listing) => app(PublicStoreProduct::class)->row($this->storefrontListingPayload($listing, $priceContext), $store))
                                    ->filter(fn ($item) => collect($item['storefrontMedia'])->where('is_main', true)->count() === 1)->unique('productId')->values();
                            } finally {
                                $batch->clear();
                            }
                        }
                        $body = ['source_listing_id' => $id, 'source_product_id' => $source['productId'], 'category_id' => $category === null ? null : (int) $category, 'rows' => $rows];
                    }
                }
            }

            return response()->json(['schema_version' => 1, 'store' => PublicStoreRead::identity($store),
                'user_id' => $current['user']['id'], 'account_role' => $current['account_role'], 'price_context' => $priceContext] + $body);
        }, customer: true);
    }
}
