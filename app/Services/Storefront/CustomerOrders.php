<?php

namespace App\Services\Storefront;

use App\Models\City;
use App\Models\Platform\Store;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\OnlineStore\OnlineStoreCheckoutService;
use App\Services\OnlineStore\StoreIdentityService;
use App\Tenancy\TenantAccessDenied;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class CustomerOrders
{
    public function __construct(private readonly OnlineStoreCheckoutService $checkout) {}

    public function options(): array
    {
        return app(CustomerDelivery::class)->cities();
    }

    public function quote(Store $store, User $actor, int $cityId, string $address, ?int $addressId = null, ?string $couponCode = null, ?array $directItems = null, ?int $shiplyCityId = null, ?int $villageId = null): array
    {
        $couponCode = mb_strtoupper(trim((string) $couponCode));
        if ($couponCode !== '' && ! config('platform.storefront_coupons_enabled')) {
            throw new TenantAccessDenied('customer_coupons_unavailable', 503);
        }
        if (DB::table('online_store_customer_checkout_quotes')->where('store_uuid', $store->id)->where('user_id', $actor->id)
            ->whereNull('sales_order_id')->where('expires_at', '>', now())->count() >= 10) {
            throw new TenantAccessDenied('checkout_quote_rate_limited', 429);
        }
        $cart = $directItems === null ? $this->cart($store, $actor) : ['items' => $directItems, 'stamp' => null];
        $source = $directItems === null ? 'cart' : 'direct';
        $savedAddress = null;
        if ($addressId !== null) {
            if (! config('platform.storefront_profile_enabled')) {
                throw new TenantAccessDenied('saved_addresses_unavailable', 503);
            }
            $savedAddress = app(CustomerProfile::class)->checkoutAddress($actor, $addressId);
            $cityId = (int) $savedAddress->city_id;
            $address = (string) $savedAddress->street_address;
            $shiplyCityId = $savedAddress->shiply_city_id === null ? null : (int) $savedAddress->shiply_city_id;
            $villageId = $savedAddress->shiply_village_id === null ? null : (int) $savedAddress->shiply_village_id;
        }
        $payload = ['account_role' => app(CustomerAccountContext::class)->roleFor($actor), 'payment_type' => 'cash', 'payment_currency' => 'ILS',
            'city_id' => $cityId, 'customer_address' => $address, 'items' => $cart['items'],
            'shiply_city_id' => $shiplyCityId, 'shiply_village_id' => $villageId,
            ...($savedAddress ? ['partner_address_id' => (int) $savedAddress->id] : []),
            ...($couponCode !== '' ? ['coupon_code' => $couponCode] : [])];
        $preview = $this->preview($actor, $payload);
        $quoteId = (string) Str::uuid();
        $expires = now()->addMinutes(5);
        DB::table('online_store_customer_checkout_quotes')->insert(['id' => $quoteId, 'store_uuid' => $store->id, 'user_id' => $actor->id,
            'payload' => json_encode(['intent' => $payload, 'source' => $source, 'cart_stamp' => $cart['stamp'], 'preview' => $preview,
                'address_revision' => $savedAddress ? app(CustomerProfile::class)->addressRevision($savedAddress) : null], JSON_THROW_ON_ERROR),
            'fingerprint' => $this->fingerprint($preview), 'expires_at' => $expires, 'created_at' => now(), 'updated_at' => now()]);

        return ['id' => $quoteId, 'source' => $source, 'expires_at' => $expires->toIso8601String(), 'payment_type' => 'cash', 'currency' => 'ILS',
            ...$this->publicPreview($preview), 'city_name' => (string) (City::findOrFail($cityId)->name_ar ?: City::findOrFail($cityId)->name_en),
            'address_id' => $savedAddress ? (int) $savedAddress->id : null];
    }

    public function confirm(Store $store, User $actor, string $quoteId): array
    {
        $quote = DB::table('online_store_customer_checkout_quotes')->where('store_uuid', $store->id)->where('user_id', $actor->id)->where('id', $quoteId)->lockForUpdate()->first();
        abort_unless($quote, 404);
        if ($quote->sales_order_id) {
            return ['order' => $this->detail($actor, (int) $quote->sales_order_id), 'replayed' => true];
        }
        if (now()->gte(Carbon::parse($quote->expires_at))) {
            throw new TenantAccessDenied('checkout_quote_expired', 409);
        }
        $saved = json_decode($quote->payload, true, flags: JSON_THROW_ON_ERROR);
        if ($saved['intent']['account_role'] !== app(CustomerAccountContext::class)->roleFor($actor)) {
            throw new TenantAccessDenied('checkout_account_role_changed', 409);
        }
        if (! empty($saved['intent']['coupon_code']) && ! config('platform.storefront_coupons_enabled')) {
            throw new TenantAccessDenied('customer_coupons_unavailable', 503);
        }
        if (isset($saved['intent']['partner_address_id'])) {
            if (! config('platform.storefront_profile_enabled')) {
                throw new TenantAccessDenied('saved_addresses_unavailable', 503);
            }
            $row = app(CustomerProfile::class)->checkoutAddress($actor, (int) $saved['intent']['partner_address_id'], confirming: true);
            if (! hash_equals($saved['address_revision'], app(CustomerProfile::class)->addressRevision($row))) {
                throw new TenantAccessDenied('checkout_address_changed', 409);
            }
        }
        $source = $saved['source'] ?? 'cart';
        if (! in_array($source, ['cart', 'direct'], true)) {
            throw new TenantAccessDenied('checkout_quote_changed', 409);
        }
        if ($source === 'cart') {
            $cart = $this->cart($store, $actor);
            if ($cart['stamp'] !== $saved['cart_stamp']) {
                throw new TenantAccessDenied('checkout_quote_changed', 409);
            }
        }
        $preview = $this->preview($actor, $saved['intent']);
        if (! hash_equals($quote->fingerprint, $this->fingerprint($preview))) {
            throw new TenantAccessDenied('checkout_quote_changed', 409);
        }
        $result = $this->checkout->checkoutPlatformCustomer($actor, $saved['intent'] + ['client_request_id' => 'platform:'.$quoteId]);
        $order = $result['order'];
        // No silent repricing even if an authority changed between preview/create.
        if (abs((float) $order->total - $preview['total']) > .001 || abs((float) $order->customer_delivery_fee - $preview['delivery_fee']) > .001
            || abs((float) $order->subtotal - $preview['subtotal']) > .001
            || abs((float) $order->discount - $preview['discount']) > .001
            || $this->lineAmounts($preview['items']) !== $this->lineAmounts($order->items->toArray())) {
            throw new TenantAccessDenied('checkout_quote_changed', 409);
        }
        DB::table('online_store_customer_checkout_quotes')->where('id', $quoteId)->update(['sales_order_id' => $order->id, 'updated_at' => now()]);
        if ($source === 'cart') {
            DB::table('online_store_customer_cart_lines')->where('store_uuid', $store->id)->where('user_id', $actor->id)->delete();
        }

        return ['order' => $this->detail($actor, (int) $order->id), 'replayed' => ! $result['created']];
    }

    public function index(User $actor, int $page, ?string $filter = null): array
    {
        $query = $this->owned($actor)->orderByDesc('id');
        match ($filter) {
            'current' => $query->whereNotIn('status', ['delivered', 'archived', 'canceled']),
            'completed' => $query->whereIn('status', ['delivered', 'archived']),
            'canceled' => $query->where('status', 'canceled'),
            default => null,
        };
        $count = (clone $query)->count();
        $rows = $query->forPage($page, 20)->get()->map(fn ($order) => $this->summary($order))->all();

        return ['orders' => $rows, 'filter' => $filter, 'pagination' => ['page' => $page, 'has_more' => $count > $page * 20, 'total' => $count]];
    }

    public function detail(User $actor, int $id): array
    {
        $order = $this->owned($actor)->whereKey($id)->with(['items', 'statusLogs', 'city'])->firstOrFail();

        return $this->summary($order) + ['subtotal' => (float) $order->subtotal, 'delivery_fee' => (float) $order->customer_delivery_fee,
            'tracking' => app(CustomerShipmentTracking::class)->forOrder($order),
            'shiply_village_name' => $order->shiply_village_name,
            'discount' => (float) $order->discount, 'address' => (string) $order->customer_address,
            'city_name' => $order->city ? (string) ($order->city->name_ar ?: $order->city->name_en) : null,
            'customer_name' => (string) $order->customer_name, 'customer_phone' => (string) $order->customer_phone,
            'payment_type' => (string) $order->payment_type,
            'items' => $order->items->where('is_hidden', false)->map(fn ($item) => ['id' => (int) $item->id, 'name' => (string) $item->product_name,
                'quantity' => (int) $item->quantity, 'unit_price' => (float) $item->unit_price, 'line_total' => (float) $item->line_total])->values()->all(),
            'history' => $order->statusLogs->sortBy('id')->map(fn ($log) => ['status' => (string) $log->to_status, 'at' => $log->created_at->toIso8601String()])->values()->all(),
            ...app(CustomerOrderCancellation::class)->state($order)];
    }

    public function cancel(Store $store, User $actor, int $id, array $data): array
    {
        $order = $this->owned($actor)->whereKey($id)->lockForUpdate()->firstOrFail();

        return app(CustomerOrderCancellation::class)->cancel($store, $actor, $order, $data)
            + ['order' => $this->detail($actor, $id)];
    }

    private function summary(SalesOrder $order): array
    {
        return ['id' => (int) $order->id, 'number' => (string) $order->serial_number, 'status' => (string) $order->status, 'currency' => 'ILS',
            'total' => (float) $order->total, 'created_at' => $order->created_at->toIso8601String()];
    }

    private function owned(User $actor)
    {
        $link = app(StoreIdentityService::class)->activeLink($actor, app(CustomerAccountContext::class)->roleFor($actor));

        return SalesOrder::where('origin', SalesOrder::ORIGIN_STORE)->where('origin_user_id', $actor->id)
            ->where('partner_type', $link->role)->where('partner_id', $link->party()->id);
    }

    private function cart(Store $store, User $actor): array
    {
        $rows = DB::table('online_store_customer_cart_lines')->where('store_uuid', $store->id)->where('user_id', $actor->id)->orderBy('line_key')->limit(101)->get();
        if ($rows->isEmpty() || $rows->count() > 100) {
            throw ValidationException::withMessages(['cart' => ['A current non-empty cart is required.']]);
        }
        foreach ($rows as $line) {
            if ($line->quantity < 1 || $line->quantity > 999 || ($line->size_color_id !== null && $line->size_id === null)) {
                throw ValidationException::withMessages(['cart' => ['Review the selected quantities and options.']]);
            }
        }
        $items = $rows->map(fn ($line) => ['listing_id' => (int) $line->listing_id, 'size_id' => $line->size_id === null ? null : (int) $line->size_id,
            'size_color_id' => $line->size_color_id === null ? null : (int) $line->size_color_id, 'quantity' => (int) $line->quantity])->all();
        $stamp = $rows->map(fn ($line) => [(int) $line->id, $line->line_key, (int) $line->quantity])->all();

        return ['items' => $items, 'stamp' => hash('sha256', json_encode($stamp, JSON_THROW_ON_ERROR))];
    }

    private function preview(User $actor, array $payload): array
    {
        $destination = app(CustomerDelivery::class)->destination((int) $payload['city_id'], $payload['shiply_city_id'] ?? null, $payload['shiply_village_id'] ?? null);
        $city = City::where('is_active', true)->find($payload['city_id']);
        $fee = $city?->currentDeliveryFee();
        if ($fee === null || $fee < 0) {
            throw ValidationException::withMessages(['city_id' => ['A configured delivery fee is required.']]);
        }
        $preview = $this->checkout->previewCustomerCashOrder($actor, $payload);
        if (! preg_match('/^\+?[0-9 ()-]{6,32}$/D', $preview['customer_phone'])) {
            throw ValidationException::withMessages(['account' => ['A registered contact phone is required.']]);
        }

        return $preview + ['shipping' => $destination];
    }

    private function fingerprint(array $preview): string
    {
        return hash('sha256', json_encode($preview, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
    }

    private function publicPreview(array $preview): array
    {
        return ['subtotal' => $preview['subtotal'], 'discount' => $preview['discount'], 'coupon_code' => $preview['coupon_code'],
            'shipping' => $preview['shipping'],
            'delivery_fee' => $preview['delivery_fee'], 'total' => $preview['total'],
            'customer_name' => $preview['customer_name'], 'customer_phone' => $preview['customer_phone'], 'address' => $preview['address'],
            'items' => array_map(fn ($item) => ['listing_id' => $item['listing_id'], 'name' => $item['name'], 'quantity' => $item['quantity'],
                'price_context' => $item['price_context'],
                'unit_price' => $item['unit_price'], 'line_total' => $item['line_total']], $preview['items'])];
    }

    private function lineAmounts(array $items): array
    {
        $rows = array_map(fn ($item) => implode(':', [(int) $item['product_id'], (int) ($item['size_id'] ?? 0),
            (int) ($item['size_color_id'] ?? 0), (int) $item['quantity'], number_format((float) $item['unit_price'], 2, '.', '')]), $items);
        sort($rows);

        return $rows;
    }
}
