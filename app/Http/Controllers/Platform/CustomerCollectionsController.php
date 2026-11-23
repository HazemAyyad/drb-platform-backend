<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\API\Store\StoreBaseController;
use App\Models\Platform\Store;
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
use Illuminate\Validation\ValidationException;

/** Saved intent only. This surface never reserves stock or creates an order. */
final class CustomerCollectionsController extends StoreBaseController
{
    public function handle(Request $request, string $slug, string $resource, StorefrontAccess $access, CustomerSessions $sessions)
    {
        if (! CustomerSessions::tokenMatches((string) $request->bearerToken(), (string) $request->header('X-Store-ID'))) {
            throw new TenantAccessDenied('customer_session_invalid', 401);
        }

        return $access->run($request, $slug, function (Store $store) use ($request, $resource, $sessions) {
            if (! config('platform.storefront_collections_enabled')) {
                throw new TenantAccessDenied('customer_collections_unavailable', 503);
            }
            $userId = $sessions->current($request, $store)['user']['id'];
            if ($request->isMethod('post') && $resource === 'cart/merge') {
                $this->mergeCart($request, $store, $userId);
            } elseif ($request->isMethod('put')) {
                $resource === 'cart' ? $this->putCart($request, $store, $userId) : $this->putFavorite($request, $store, $userId);
            } elseif ($request->isMethod('delete')) {
                $this->validateFields($request, []);
                $this->cart($store, $userId)->delete();
            } else {
                $this->validateFields($request, []);
            }

            return response()->json($this->snapshot($store, $userId));
        }, customer: true, write: ! $request->isMethod('get'));
    }

    private function cart(Store $store, int $userId)
    {
        return DB::table('online_store_customer_cart_lines')->where('store_uuid', $store->id)->where('user_id', $userId);
    }

    private function favorites(int $userId)
    {
        return DB::table('online_store_favorites')->where('user_id', $userId);
    }

    private function validateFields(Request $request, array $rules): array
    {
        $selectors = ['store_id', 'store_uuid', 'tenant_id', 'organization_id', 'organization_uuid'];
        if (array_diff(array_keys($request->all()), [...array_keys($rules), ...$selectors])) {
            throw ValidationException::withMessages(['request' => ['Unsupported customer collection fields.']]);
        }

        return $request->validate($rules);
    }

    private function products(array $ids, Store $store): array
    {
        if ($ids === []) {
            return [];
        }
        $catalog = app(StorefrontCatalogService::class);
        $listings = $catalog->eligible($catalog->eligibleQuery()->whereIn('id', array_unique($ids))->limit(200));
        app(StorefrontReadBatch::class)->prepare($listings);

        return $listings->mapWithKeys(function ($listing) use ($store) {
            $raw = $this->storefrontListingPayload($listing, app(CustomerAccountContext::class)->priceContext());

            return $raw['available'] ? [(int) $listing->id => app(PublicStoreProduct::class)->row($raw, $store)] : [];
        })->all();
    }

    private function putFavorite(Request $request, Store $store, int $userId): void
    {
        $data = $this->validateFields($request, ['listing_id' => 'required|integer|min:1', 'is_favorite' => 'required|boolean']);
        $id = (int) $data['listing_id'];
        if (! $data['is_favorite']) {
            $this->favorites($userId)->where('online_store_listing_id', $id)->delete();

            return;
        }
        abort_unless(isset($this->products([$id], $store)[$id]), 404);
        if ($this->favorites($userId)->where('online_store_listing_id', $id)->exists()) {
            return;
        }
        if ($this->favorites($userId)->count() >= 100) {
            throw ValidationException::withMessages(['favorites' => ['Favorite limit reached.']]);
        }
        DB::table('online_store_favorites')->insert(['user_id' => $userId, 'online_store_listing_id' => $id, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function putCart(Request $request, Store $store, int $userId): void
    {
        $data = $this->validateFields($request, ['listing_id' => 'required|integer|min:1', 'size_id' => 'nullable|integer|min:1',
            'size_color_id' => 'nullable|integer|min:1', 'quantity' => 'required|integer|min:0|max:999']);
        $this->writeCart($store, $userId, $data);
    }

    private function mergeCart(Request $request, Store $store, int $userId): void
    {
        $data = $this->validateFields($request, [
            'client_request_id' => 'required|uuid', 'items' => 'required|array|min:1|max:100',
            'items.*' => 'required|array:listing_id,size_id,size_color_id,quantity',
            'items.*.listing_id' => 'required|integer|min:1',
            'items.*.quantity' => 'required|integer|min:1|max:999',
            'items.*.size_id' => 'nullable|integer|min:1',
            'items.*.size_color_id' => 'nullable|integer|min:1',
        ]);
        $items = collect($data['items'])->map(fn ($row) => [
            'listing_id' => (int) $row['listing_id'], 'quantity' => (int) $row['quantity'],
            'size_id' => isset($row['size_id']) ? (int) $row['size_id'] : null,
            'size_color_id' => isset($row['size_color_id']) ? (int) $row['size_color_id'] : null,
        ])->sortBy(fn ($row) => $row['listing_id'].':'.($row['size_id'] ?? 0).':'.($row['size_color_id'] ?? 0))->values();
        $keys = $items->map(fn ($row) => $row['listing_id'].':'.($row['size_id'] ?? 0).':'.($row['size_color_id'] ?? 0));
        if ($keys->unique()->count() !== $items->count()) {
            throw ValidationException::withMessages(['items' => ['Each selected option must occur once.']]);
        }
        $fingerprint = hash('sha256', json_encode($items->all(), JSON_THROW_ON_ERROR));
        $receipts = DB::table('online_store_customer_cart_merges')->where('store_uuid', $store->id)->where('user_id', $userId);
        $requestId = strtolower($data['client_request_id']);
        if ($previous = (clone $receipts)->where('client_request_id', $requestId)->lockForUpdate()->first()) {
            if (! hash_equals($previous->fingerprint, $fingerprint)) {
                throw new TenantAccessDenied('cart_merge_request_changed', 409);
            }

            return;
        }
        // The access boundary wraps every write in one store-locked transaction.
        // Any stale listing, invalid option or stock failure rolls back ALL lines.
        foreach ($items as $index => $row) {
            $quantity = (int) $this->cart($store, $userId)->where('line_key', $keys[$index])->sum('quantity') + $row['quantity'];
            if ($quantity > 999) {
                throw ValidationException::withMessages(['items' => ['Merged quantity exceeds the cart limit.']]);
            }
            $this->writeCart($store, $userId, [...$row, 'quantity' => $quantity]);
        }
        DB::table('online_store_customer_cart_merges')->insert([
            'store_uuid' => $store->id, 'user_id' => $userId, 'client_request_id' => $requestId,
            'fingerprint' => $fingerprint, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function writeCart(Store $store, int $userId, array $data): void
    {
        $id = (int) $data['listing_id'];
        $size = isset($data['size_id']) ? (int) $data['size_id'] : null;
        $color = isset($data['size_color_id']) ? (int) $data['size_color_id'] : null;
        $quantity = (int) $data['quantity'];
        $key = $id.':'.($size ?? 0).':'.($color ?? 0);
        if ($quantity === 0) {
            $this->cart($store, $userId)->where('line_key', $key)->delete();

            return;
        }
        $item = $this->products([$id], $store)[$id] ?? null;
        abort_unless($item, 404);
        $selected = $this->selection($item, $size, $color);
        $others = (int) $this->cart($store, $userId)->where('listing_id', $id)->where('line_key', '!=', $key)->sum('quantity');
        if (! $item['purchasable'] || $quantity > $selected['available'] || $quantity + $others > $item['stock']) {
            throw ValidationException::withMessages(['quantity' => ['Requested quantity is unavailable.']]);
        }
        if (! $this->cart($store, $userId)->where('line_key', $key)->exists() && $this->cart($store, $userId)->count() >= 100) {
            throw ValidationException::withMessages(['cart' => ['Cart limit reached.']]);
        }
        $values = ['listing_id' => $id, 'size_id' => $size, 'size_color_id' => $color, 'quantity' => $quantity, 'updated_at' => now()];
        if ($this->cart($store, $userId)->where('line_key', $key)->exists()) {
            $this->cart($store, $userId)->where('line_key', $key)->update($values);
        } else {
            DB::table('online_store_customer_cart_lines')->insert($values + ['store_uuid' => $store->id, 'user_id' => $userId, 'line_key' => $key, 'created_at' => now()]);
        }
    }

    private function selection(array $item, ?int $size, ?int $color, ?int $productQuantity = null): array
    {
        if ($item['itemSizes'] === [] && $size === null && $color === null) {
            return $this->quantityPrice($item, (float) $item['normailPrice'], [
                'retail' => $item['quantity_pricing']['retail_unit_price'] ?? null,
                'wholesale' => $item['quantity_pricing']['wholesale_unit_price'] ?? null,
            ], $productQuantity) + ['available' => (int) $item['stock'], 'label' => null];
        }
        foreach ($item['itemSizes'] as $option) {
            if ((int) $option['id'] !== $size) {
                continue;
            }
            foreach ($option['itemSizeColor'] as $variant) {
                if ((int) $variant['id'] === $color && is_numeric($variant['normailPrice'])) {
                    return $this->quantityPrice($item, (float) $variant['normailPrice'], $variant['quantity_prices'] ?? [], $productQuantity) + ['available' => (int) $variant['stock'],
                        'label' => trim($option['size'].' / '.$variant['colorAr'])];
                }
            }
        }
        throw ValidationException::withMessages(['variant' => ['Select a variant belonging to this listing.']]);
    }

    private function snapshot(Store $store, int $userId): array
    {
        $cart = $this->cart($store, $userId)->orderBy('id')->limit(100)->get();
        $favorites = $this->favorites($userId)->orderByDesc('id')->limit(100)->get();
        $products = $this->products([...$cart->pluck('listing_id')->all(), ...$favorites->pluck('online_store_listing_id')->all()], $store);
        $totals = $cart->groupBy('listing_id')->map(fn ($rows) => (int) $rows->sum('quantity'));
        $productTotals = [];
        $productMinimums = [];
        foreach ($cart as $line) {
            if ($item = $products[(int) $line->listing_id] ?? null) {
                $productId = $item['productId'];
                $productTotals[$productId] = ($productTotals[$productId] ?? 0) + (int) $line->quantity;
                $productMinimums[$productId] = max($productMinimums[$productId] ?? 1, $item['minimum_sale_quantity'] ?? 1);
            }
        }
        $allAvailable = true;
        $subtotal = 0;
        $rows = $cart->map(function ($line) use ($products, $totals, $productTotals, $productMinimums, &$allAvailable, &$subtotal) {
            $id = (int) $line->listing_id;
            $item = $products[$id] ?? null;
            $selected = null;
            if ($item) {
                try {
                    $selected = $this->selection($item, $line->size_id === null ? null : (int) $line->size_id, $line->size_color_id === null ? null : (int) $line->size_color_id, $productTotals[$item['productId']]);
                } catch (ValidationException) { /* Keep removable intent, never an old price. */
                }
            }
            $valid = $selected && $selected['price'] !== null && $item['purchasable'] && $selected['available'] >= $line->quantity && $totals[$id] <= $item['stock']
                && $productTotals[$item['productId']] >= $productMinimums[$item['productId']];
            $total = $selected && $selected['price'] !== null ? round($selected['price'] * $line->quantity, 2) : null;
            $allAvailable = $allAvailable && (bool) $valid;
            if ($valid) {
                $subtotal += $total;
            }

            return ['key' => $line->line_key, 'listing_id' => $id, 'size_id' => $line->size_id === null ? null : (int) $line->size_id,
                'size_color_id' => $line->size_color_id === null ? null : (int) $line->size_color_id, 'quantity' => (int) $line->quantity,
                'item' => $item, 'option_label' => $selected['label'] ?? null, 'available_quantity' => $selected['available'] ?? 0,
                'available' => (bool) $valid, 'unit_price' => $selected['price'] ?? null, 'line_total' => $total,
                'price_context' => $selected['price_context'] ?? null];
        })->all();

        return ['schema_version' => 1, 'store' => PublicStoreRead::identity($store), 'user_id' => $userId,
            'cart' => $rows, 'favorites' => $favorites->map(fn ($favorite) => ['listing_id' => (int) $favorite->online_store_listing_id,
                'item' => $products[(int) $favorite->online_store_listing_id] ?? null])->all(),
            'totals' => ['subtotal' => $allAvailable ? round($subtotal, 2) : null, 'all_lines_available' => $allAvailable, 'checkout_enabled' => false]];
    }

    private function quantityPrice(array $item, float $base, array $prices, ?int $quantity): array
    {
        $context = $item['price_context'] ?? 'retail';
        $rule = $item['quantity_pricing'] ?? [];
        if ($quantity === null || ($rule['wholesale_min_quantity'] ?? null) === null) {
            return ['price' => $base, 'price_context' => $context];
        }
        $wholesale = ($rule['wholesale_enabled'] ?? false) && ($rule['eligible'] ?? false) && $quantity >= $rule['wholesale_min_quantity'];
        $value = $wholesale ? ($prices['wholesale'] ?? null) : (($rule['retail_enabled'] ?? true) ? ($prices['retail'] ?? null) : null);

        return ['price' => is_numeric($value) && $value >= 0 ? (float) $value : null, 'price_context' => $wholesale ? 'wholesale' : 'retail'];
    }
}
