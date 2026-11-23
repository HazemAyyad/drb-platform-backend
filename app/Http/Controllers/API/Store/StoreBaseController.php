<?php

namespace App\Http\Controllers\API\Store;

use App\Http\Controllers\Controller;
use App\Http\Resources\OnlineStore\StorefrontListingResource;
use App\Models\OnlineStore\OnlineStoreCategory;
use App\Models\OnlineStore\OnlineStoreListing;
use App\Models\Store\StoreCategory;
use App\Models\Store\StoreProduct;
use App\Models\Store\StoreShiplyCity;
use App\Models\Store\StoreSubCategory;
use App\Models\Store\StoreUser;
use App\Services\OnlineStore\StoreActivityTracker;
use App\Services\OnlineStore\StorefrontReadBatch;
use App\Services\OnlineStore\StorefrontSalePolicy;
use App\Services\OnlineStore\StoreIdentityService;
use App\Services\Storefront\CustomerAccountContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StoreBaseController extends Controller
{
    protected function rowsResponse($rows): array
    {
        $items = collect($rows)->values();

        return [
            'rows' => $items,
            'paginationInfo' => [
                'totalRowsCount' => $items->count(),
                'totalPagesCount' => 1,
            ],
        ];
    }

    protected function storeUserFromRequest(Request $request): ?StoreUser
    {
        return app(StoreActivityTracker::class)->actor($request);
    }

    protected function cityPayload(?int $shiplyId, ?string $fallbackName = null): array
    {
        $city = $shiplyId
            ? StoreShiplyCity::query()
                ->where('shiply_id', $shiplyId)
                ->whereNull('deleted_at_remote')
                ->first()
            : null;

        $name = $city?->name ?? $fallbackName ?? '';
        $id = $city?->shiply_id ?? $shiplyId ?? 0;

        return [
            'id' => (int) $id,
            'cityNameAr' => $name,
            'cityNameEng' => $name,
            'cityNameAbree' => $name,
            'deliver' => 0.0,
            'isShow' => true,
            'userIdAdd' => null,
            'dateAdd' => $this->dateString($city?->created_at),
            'userUpdate' => null,
            'dateUpdate' => $this->dateString($city?->updated_at),
        ];
    }

    protected function userPayload(StoreUser $user): array
    {
        $cityId = is_numeric($user->city) ? (int) $user->city : null;
        $name = (string) ($user->name ?? '');
        $email = (string) ($user->email ?? '');

        return [
            'id' => (string) $user->id,
            'userName' => $email,
            'normalizedUserName' => mb_strtoupper($email),
            'email' => $email,
            'normalizedEmail' => mb_strtoupper($email),
            'emailConfirmed' => (bool) $user->email_verified_at,
            'passwordHash' => '',
            'securityStamp' => '',
            'concurrencyStamp' => '',
            'phoneNumber' => $user->phone,
            'phoneNumberConfirmed' => false,
            'twoFactorEnabled' => false,
            'lockoutEnd' => null,
            'lockoutEnabled' => false,
            'accessFailedCount' => 0,
            'address' => $user->address,
            'profileImageUrl' => $user->profile_image_path
                ? $this->storefrontMediaPath('storage/'.$user->profile_image_path)
                : null,
            'block' => (bool) ($user->is_blocked ?? false),
            'fullName' => $name,
            'phoneNumber2' => $user->sub_phone,
            'typeUser' => $user->type ?: 'User',
            'accountRoles' => app(StoreIdentityService::class)->activeRoles($user),
            'userToken' => '',
            'dateAdd' => $this->dateString($user->created_at),
            'userUpdate' => '',
            'dateUpdate' => $this->dateString($user->updated_at),
            'cityId' => $cityId,
            'city' => $this->cityPayload($cityId, is_numeric($user->city) ? null : $user->city),
            'mainOrders' => [],
            'roles' => [],
        ];
    }

    protected function categoryPayload(StoreCategory $category): array
    {
        return [
            'id' => (int) $category->id,
            'nameAr' => (string) ($category->nameAr ?? ''),
            'nameEng' => (string) ($category->nameEng ?? $category->nameAr ?? ''),
            'nameAbree' => (string) ($category->nameAbree ?? $category->nameAr ?? ''),
            'descriptionAr' => (string) ($category->descriptionAr ?? ''),
            'descriptionEng' => (string) ($category->descriptionEng ?? ''),
            'descriptionAbree' => (string) ($category->descriptionAbree ?? ''),
            'imageUrl' => (string) ($category->imageUrl ?? ''),
            'isShow' => (bool) ($category->isShow ?? true),
            'userAdd' => (string) ($category->userAdd ?? ''),
            'dateAdd' => $this->dateString($category->dateAdd ?? $category->created_at),
            'userEdit' => (string) ($category->userEdit ?? ''),
            'dateEdit' => $this->dateString($category->dateEdit ?? $category->updated_at),
            'supCategories' => [],
        ];
    }

    protected function onlineStoreCategoryPayload(OnlineStoreCategory $category, bool $withChildren = true): array
    {
        $names = (array) $category->name_translations;
        $descriptions = (array) $category->description_translations;
        $children = $withChildren
            ? $category->children->map(fn (OnlineStoreCategory $child) => $this->onlineStoreCategoryPayload($child, true))->values()
            : collect();

        return [
            'id' => (int) $category->id,
            'categoryId' => (int) $category->id,
            'parentId' => $category->parent_id === null ? null : (int) $category->parent_id,
            'nameAr' => (string) ($names['ar'] ?? $names['en'] ?? $names['he'] ?? ''),
            'nameEng' => (string) ($names['en'] ?? $names['ar'] ?? $names['he'] ?? ''),
            'nameAbree' => (string) ($names['he'] ?? $names['ar'] ?? $names['en'] ?? ''),
            'descriptionAr' => (string) ($descriptions['ar'] ?? $descriptions['en'] ?? $descriptions['he'] ?? ''),
            'descriptionEng' => (string) ($descriptions['en'] ?? $descriptions['ar'] ?? $descriptions['he'] ?? ''),
            'descriptionAbree' => (string) ($descriptions['he'] ?? $descriptions['ar'] ?? $descriptions['en'] ?? ''),
            'imageUrl' => $this->storefrontMediaPath($category->image_path),
            'isShow' => (bool) $category->is_active,
            'sortOrder' => (int) $category->sort_order,
            'userAdd' => '',
            'dateAdd' => $this->dateString($category->created_at),
            'userEdit' => '',
            'dateEdit' => $this->dateString($category->updated_at),
            'supCategories' => $children,
            'children' => $children,
        ];
    }

    protected function storefrontListingPayload(OnlineStoreListing $listing, string $priceContext = 'retail'): array
    {
        if (! in_array($priceContext, ['retail', 'wholesale'], true)) {
            throw new \LogicException('Invalid trusted price context.');
        }
        $policy = app(StorefrontSalePolicy::class);
        $accountContext = app(CustomerAccountContext::class);
        $channels = $policy->channels($listing);
        $resolvedContext = $policy->catalogContext($listing, $priceContext === 'wholesale' ? 'seller' : 'customer', $accountContext->approvedWholesale());
        $priceContext = $resolvedContext ?? 'retail';
        $eligibleWholesale = $channels['wholesale'] && $policy->eligible($listing, $accountContext->approvedWholesale());
        $listing->loadMissing(['product', 'mediaPresentations']);
        $product = $listing->product;
        $storefront = (new StorefrontListingResource($listing))->toArray(request());
        $media = collect($storefront['media'])->map(function (array $item) {
            $item['path'] = $this->storefrontMediaPath($item['path'] ?? null);
            if (isset($item['media_metadata']['poster_path'])) {
                $item['media_metadata']['poster_path'] = $this->storefrontMediaPath($item['media_metadata']['poster_path']);
            }

            return $item;
        });
        $legacyMedia = fn ($types) => $media->whereIn('source_type', (array) $types)->map(fn (array $item) => [
            'id' => (int) $item['id'],
            'imageUrl' => (string) $item['path'],
            'itemId' => (int) $listing->product_id,
        ])->values();
        $prices = $storefront['store_prices'];
        $availability = $storefront['availability'];
        $availability['visible'] = $availability['visible'] && $resolvedContext !== null;
        $availability['purchasable'] = $availability['purchasable'] && $resolvedContext !== null;
        $threshold = $listing->wholesale_min_quantity;
        $minimumPurchase = max(1, (int) ($listing->minimum_sale_quantity ?? 1), ! $channels['retail'] && $eligibleWholesale ? (int) ($threshold ?? 1) : 1);
        $availability['purchasable'] = $availability['purchasable'] && (int) $availability['available_qty'] >= $minimumPurchase;
        $quantityPricing = [
            'retail_enabled' => (bool) $channels['retail'], 'wholesale_enabled' => (bool) $channels['wholesale'],
            'wholesale_min_quantity' => $threshold, 'eligibility' => $listing->wholesale_eligibility ?? 'approved_accounts',
            'eligible' => (bool) $eligibleWholesale,
            'retail_unit_price' => $channels['retail'] ? ($prices['retail']['final'] ?? null) : null,
            'retail_old_price' => $channels['retail'] && ($prices['retail']['discount'] ?? 0) > 0 ? ($prices['retail']['base'] ?? null) : null,
            'wholesale_unit_price' => $eligibleWholesale ? ($prices['wholesale']['final'] ?? null) : null,
            'wholesale_old_price' => $eligibleWholesale && ($prices['wholesale']['discount'] ?? 0) > 0 ? ($prices['wholesale']['base'] ?? null) : null,
        ];
        $retail = is_array($prices[$priceContext] ?? null) ? $prices[$priceContext] : null;
        $retailBase = (float) ($retail['base'] ?? 0);
        $retailFinal = (float) ($retail['final'] ?? $retailBase);
        $retailDiscount = (float) ($retail['discount'] ?? 0);
        $discountPercent = $retailBase > 0 && $retailDiscount > 0
            ? round(($retailDiscount / $retailBase) * 100, 2)
            : 0.0;
        $video = $media->first(fn (array $item) => ($item['media_metadata']['media_type'] ?? null) === 'video'
            || str_starts_with((string) ($item['media_metadata']['mime_type'] ?? ''), 'video/'));
        $reviewCount = (int) ($listing->published_reviews_count ?? 0);
        $averageRating = $reviewCount > 0
            ? (float) ($listing->published_reviews_avg_rating ?? 0)
            : 0.0;

        return [
            'id' => (int) $listing->product_id,
            'productId' => (int) $listing->product_id,
            'listingId' => (int) $listing->id,
            'minimum_sale_quantity' => max(1, (int) ($listing->minimum_sale_quantity ?? 1)),
            'price_context' => $priceContext,
            'account_role' => $accountContext->audienceRole(),
            'quantity_pricing' => $quantityPricing,
            'minimum_purchase_quantity' => $minimumPurchase,
            'listingStatus' => (string) $listing->status,
            'readinessState' => (string) $storefront['readiness_state'],
            'nameAr' => (string) (($listing->name_translations['ar'] ?? null) ?: ($product->nameAr ?? $storefront['display']['name'] ?? '')),
            'nameEng' => (string) (($listing->name_translations['en'] ?? null) ?: ($product->nameEng ?? $storefront['display']['name'] ?? '')),
            'nameAbree' => (string) (($listing->name_translations['he'] ?? null) ?: ($product->nameAbree ?? $storefront['display']['name'] ?? '')),
            'isShow' => true,
            'descriptionAr' => (string) (($listing->description_translations['ar'] ?? null) ?: ($product->descriptionAr ?? $storefront['display']['description'] ?? '')),
            'descriptionEng' => (string) (($listing->description_translations['en'] ?? null) ?: ($product->descriptionEng ?? $storefront['display']['description'] ?? '')),
            'descriptionAbree' => (string) (($listing->description_translations['he'] ?? null) ?: ($product->descriptionAbree ?? $storefront['display']['description'] ?? '')),
            'videoUrl' => $video['path'] ?? null,
            'normailPrice' => $retailFinal,
            'oldPrice' => $retailDiscount > 0 ? $retailBase : null,
            'wholesalePrice' => (float) (($prices['wholesale']['final'] ?? null) ?? 0),
            'stock' => (int) ($availability['available_qty'] ?? 0),
            'available' => (bool) ($availability['visible'] ?? false),
            'purchasable' => (bool) ($availability['purchasable'] ?? false) && ($retailBase > 0 || collect($prices['variants'] ?? [])->contains(fn ($row) => ($row[$priceContext]['base'] ?? 0) > 0)),
            'model' => (string) ($product->model ?? ''),
            'isNewItem' => (bool) $listing->is_new,
            'isMoreSales' => (bool) ($product->isMoreSales ?? false),
            'rate' => $averageRating,
            'reviewCount' => $reviewCount,
            'manufactureYear' => $product?->manufactureYear ? (int) $product->manufactureYear : null,
            'discount' => $discountPercent,
            'userIdAdd' => null,
            'dateAdd' => $this->dateString($listing->created_at),
            'userIdUpdate' => null,
            'dateUpdate' => $this->dateString($listing->updated_at),
            'supCategory' => [],
            'normalImagesItems' => $legacyMedia(['normal_image', 'store_specific', 'variant']),
            '_3DImagesItems' => $legacyMedia('image3d'),
            'viewImagesItems' => $legacyMedia('view_image'),
            'itemSizes' => $this->listingVariantPayload($listing, $prices, $availability, $priceContext, $quantityPricing),
            'storefrontMedia' => $media->values()->all(),
            'storePrices' => $prices,
            'availability' => $availability,
            'storePresentation' => $storefront['detail_presentation'] ?? null,
        ];
    }

    private function listingVariantPayload(OnlineStoreListing $listing, array $prices, array $availability, string $priceContext = 'retail', array $quantityPricing = []): array
    {
        $priceByVariant = collect($prices['variants'] ?? [])->keyBy('id');
        $availabilityByVariant = collect($availability['variants'] ?? [])->keyBy('size_color_id');
        $rows = $listing->product->relationLoaded('sizes')
            ? StorefrontReadBatch::variantRows($listing->product)
            : DB::table('sizes')
                ->join('size_colors', 'size_colors.sizeId', '=', 'sizes.id')
                ->where('sizes.itemId', $listing->product_id)
                ->orderBy('sizes.id')->orderBy('size_colors.id')
                ->get([
                    'sizes.id as size_id', 'sizes.size', 'sizes.description',
                    'size_colors.id as color_id', 'size_colors.colorAr', 'size_colors.colorEn', 'size_colors.colorAbbr',
                ]);

        $listingAvailable = max(0, (int) ($availability['available_qty'] ?? 0));

        return $rows->groupBy('size_id')->map(function ($variants, $sizeId) use ($listing, $priceByVariant, $availabilityByVariant, $listingAvailable, $priceContext, $quantityPricing) {
            $first = $variants->first();

            return [
                'id' => (int) $sizeId,
                'itemId' => (int) $listing->product_id,
                'size' => (string) ($first->size ?? ''),
                'discount' => null,
                'description' => (string) ($first->description ?? ''),
                'itemSizeColor' => $variants->map(function ($variant) use ($priceByVariant, $availabilityByVariant, $listingAvailable, $priceContext, $quantityPricing) {
                    $priceRow = $priceByVariant->get((int) $variant->color_id);
                    $price = is_array($priceRow) ? ($priceRow[$priceContext] ?? null) : null;
                    $stock = $availabilityByVariant->get((int) $variant->color_id);
                    $base = is_array($price) ? (float) ($price['base'] ?? 0) : null;
                    $discount = is_array($price) ? (float) ($price['discount'] ?? 0) : 0.0;

                    return [
                        'id' => (int) $variant->color_id,
                        'sizeId' => (int) $variant->size_id,
                        'colorAr' => (string) ($variant->colorAr ?? ''),
                        'colorEn' => (string) ($variant->colorEn ?? ''),
                        'colorAbbr' => (string) ($variant->colorAbbr ?? ''),
                        'normailPrice' => is_array($price) ? (float) ($price['final'] ?? $base ?? 0) : null,
                        'wholesalePrice' => null,
                        'quantity_prices' => [
                            'retail' => ($quantityPricing['retail_enabled'] ?? true) ? ($priceRow['retail']['final'] ?? null) : null,
                            'retail_old' => ($quantityPricing['retail_enabled'] ?? true) && ($priceRow['retail']['discount'] ?? 0) > 0 ? ($priceRow['retail']['base'] ?? null) : null,
                            'wholesale' => ($quantityPricing['eligible'] ?? false) ? ($priceRow['wholesale']['final'] ?? null) : null,
                            'wholesale_old' => ($quantityPricing['eligible'] ?? false) && ($priceRow['wholesale']['discount'] ?? 0) > 0 ? ($priceRow['wholesale']['base'] ?? null) : null,
                        ],
                        'discount' => $base && $discount > 0 ? round(($discount / $base) * 100, 2) : null,
                        'stock' => min($listingAvailable, (int) ($stock['available_qty'] ?? 0)),
                    ];
                })->values(),
            ];
        })->values()->all();
    }

    protected function subCategoryPayload(StoreSubCategory $category): array
    {
        return [
            'id' => (int) $category->id,
            'nameAr' => (string) ($category->nameAr ?? ''),
            'nameEng' => (string) ($category->nameEng ?? $category->nameAr ?? ''),
            'nameAbree' => (string) ($category->nameAbree ?? $category->nameAr ?? ''),
            'descriptionAr' => (string) ($category->descriptionAr ?? ''),
            'descriptionEng' => (string) ($category->descriptionEng ?? ''),
            'descriptionAbree' => (string) ($category->descriptionAbree ?? ''),
            'imageUrl' => (string) ($category->imageUrl ?? ''),
            'isShow' => (bool) ($category->isShow ?? true),
            'mainCategoryId' => $category->mainCategoryId ? (int) $category->mainCategoryId : null,
            'userAdd' => (string) ($category->userAdd ?? ''),
            'dateAdd' => $this->dateString($category->dateAdd ?? $category->created_at),
            'userEdit' => (string) ($category->userEdit ?? ''),
            'dateEdit' => $this->dateString($category->dateEdit ?? $category->updated_at),
        ];
    }

    protected function productPayload(StoreProduct $product): array
    {
        $dateAdd = $this->dateString($product->dateAdd ?? $product->created_at);
        $dateUpdate = $this->dateString($product->dateUpdate ?? $product->updated_at);

        return [
            'id' => (int) $product->id,
            'listingId' => $product->onlineStoreListing
                ? (int) $product->onlineStoreListing->getKey()
                : null,
            'nameAr' => (string) ($product->nameAr ?? ''),
            'nameEng' => (string) ($product->nameEng ?? $product->nameAr ?? ''),
            'nameAbree' => (string) ($product->nameAbree ?? $product->nameAr ?? ''),
            'isShow' => (bool) ($product->isShow ?? true),
            'descriptionAr' => (string) ($product->descriptionAr ?? ''),
            'descriptionEng' => (string) ($product->descriptionEng ?? ''),
            'descriptionAbree' => (string) ($product->descriptionAbree ?? ''),
            'videoUrl' => $product->videoUrl,
            'normailPrice' => (float) ($product->normailPrice ?? $product->price ?? 0),
            'wholesalePrice' => (float) ($product->wholesalePrice ?? 0),
            'stock' => (int) ($product->stock ?? 0),
            'model' => (string) ($product->model ?? ''),
            'isNewItem' => (bool) ($product->isNewItem ?? true),
            'isMoreSales' => (bool) ($product->isMoreSales ?? false),
            'rate' => (float) ($product->rate ?? 0),
            'manufactureYear' => $product->manufactureYear ? (int) $product->manufactureYear : null,
            'discount' => (float) ($product->discount ?? 0),
            'userIdAdd' => $product->userIdAdd !== null
                ? (string) $product->userIdAdd
                : null,
            'dateAdd' => $dateAdd,
            'userIdUpdate' => $product->userIdUpdate !== null
                ? (string) $product->userIdUpdate
                : null,
            'dateUpdate' => $dateUpdate,
            'supCategory' => $product->subCategories->map(fn ($cat) => $this->subCategoryPayload($cat))->values(),
            'normalImagesItems' => $product->normalImages->map(fn ($img) => $this->imagePayload($img, $product->id))->values(),
            '_3DImagesItems' => $product->image3d->map(fn ($img) => $this->imagePayload($img, $product->id))->values(),
            'viewImagesItems' => $product->viewImages->map(fn ($img) => $this->imagePayload($img, $product->id))->values(),
            'itemSizes' => $product->sizes->map(fn ($size) => [
                'id' => $size->id ? (int) $size->id : null,
                'itemId' => $size->itemId ? (int) $size->itemId : (int) $product->id,
                'size' => (string) ($size->size ?? ''),
                'discount' => $size->discount !== null ? (float) $size->discount : null,
                'description' => (string) ($size->description ?? ''),
                'itemSizeColor' => $size->colors->map(fn ($color) => [
                    'id' => $color->id ? (int) $color->id : null,
                    'sizeId' => $color->sizeId ? (int) $color->sizeId : null,
                    'colorAr' => (string) ($color->colorAr ?? ''),
                    'colorEn' => (string) ($color->colorEn ?? ''),
                    'colorAbbr' => (string) ($color->colorAbbr ?? ''),
                    'normailPrice' => $color->normailPrice !== null ? (float) $color->normailPrice : null,
                    'wholesalePrice' => $color->wholesalePrice !== null ? (float) $color->wholesalePrice : null,
                    'discount' => $color->discount !== null ? (float) $color->discount : null,
                    'stock' => $color->stock !== null ? (int) $color->stock : null,
                ])->values(),
            ])->values(),
        ];
    }

    protected function imagePayload($image, int $productId): array
    {
        return [
            'id' => (int) $image->id,
            'imageUrl' => (string) ($image->imageUrl ?? ''),
            'itemId' => (int) ($image->itemId ?? $productId),
        ];
    }

    protected function storefrontMediaPath(?string $value): string
    {
        $path = trim(str_replace('\\', '/', (string) $value));
        if ($path === '' || str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        // Store clients already use a base URL ending in /public. Content
        // uploads are persisted as public/... for admin compatibility, so
        // remove that document-root prefix from customer-facing payloads.
        return (string) preg_replace('#^(?:/?public/)+#i', '', $path);
    }

    protected function dateString($value): string
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d\TH:i:s');
        }

        if ($value) {
            return (string) $value;
        }

        return '1970-01-01T00:00:00';
    }
}
