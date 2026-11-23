<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Storefront\CustomerDelivery;
use App\Services\Storefront\CustomerOrders;
use App\Services\Storefront\CustomerProfile;
use App\Services\Storefront\CustomerSessions;
use App\Services\Storefront\PublicStoreRead;
use App\Services\Storefront\StorefrontAccess;
use App\Tenancy\TenantAccessDenied;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class CustomerOrdersController extends Controller
{
    public function index(Request $request, string $slug)
    {
        return $this->run($request, $slug, function ($orders, $store, $actor) use ($request) {
            $data = $this->validateFields($request, ['page' => 'nullable|integer|min:1|max:10000', 'filter' => 'sometimes|required|in:current,completed,canceled']);

            return $orders->index($actor, (int) ($data['page'] ?? 1), $data['filter'] ?? null);
        });
    }

    public function show(Request $request, string $slug, string $order)
    {
        return $this->run($request, $slug, function ($orders, $store, $actor) use ($request, $order) {
            $this->validateFields($request, []);

            return ['order' => $orders->detail($actor, (int) $order)];
        });
    }

    public function options(Request $request, string $slug)
    {
        return $this->run($request, $slug, function ($orders, $store, $actor) use ($request) {
            $this->validateFields($request, []);

            return ['cities' => $orders->options(), 'payment_type' => 'cash',
                'saved_addresses' => config('platform.storefront_profile_enabled') ? app(CustomerProfile::class)->addresses($actor) : []];
        }, checkout: true);
    }

    public function villages(Request $request, string $slug, string $city)
    {
        return $this->run($request, $slug, function () use ($request, $city) {
            $this->validateFields($request, []);

            return app(CustomerDelivery::class)->villages((int) $city);
        }, location: true);
    }

    public function quote(Request $request, string $slug)
    {
        return $this->run($request, $slug, function ($orders, $store, $actor) use ($request) {
            if ($request->exists('address_id') && ($request->exists('city_id') || $request->exists('address') || $request->exists('shiply_city_id') || $request->exists('shiply_village_id'))) {
                throw ValidationException::withMessages(['address_id' => ['Choose a saved address or enter an address.']]);
            }
            if (is_string($request->input('address'))) {
                $request->merge(['address' => trim($request->input('address'))]);
            }
            $data = $this->validateFields($request, ['address_id' => 'sometimes|required|integer|min:1',
                'city_id' => 'required_without:address_id|integer|min:1',
                'address' => 'required_without:address_id|string|min:5|max:500', 'coupon_code' => 'nullable|string|max:100',
                'shiply_city_id' => 'sometimes|nullable|integer|min:1', 'shiply_village_id' => 'sometimes|nullable|integer|min:1',
                'items' => 'sometimes|required|array|min:1|max:100',
                'items.*' => 'required|array:listing_id,size_id,size_color_id,quantity',
                'items.*.listing_id' => 'required|integer|min:1', 'items.*.quantity' => 'required|integer|min:1|max:999',
                'items.*.size_id' => 'nullable|integer|min:1', 'items.*.size_color_id' => 'nullable|integer|min:1']);

            return ['quote' => $orders->quote($store, $actor, (int) ($data['city_id'] ?? 0), trim($data['address'] ?? ''), isset($data['address_id']) ? (int) $data['address_id'] : null, $data['coupon_code'] ?? null, $data['items'] ?? null, isset($data['shiply_city_id']) ? (int) $data['shiply_city_id'] : null, isset($data['shiply_village_id']) ? (int) $data['shiply_village_id'] : null)];
        }, checkout: true, write: true);
    }

    public function confirm(Request $request, string $slug)
    {
        return $this->run($request, $slug, function ($orders, $store, $actor) use ($request) {
            $data = $this->validateFields($request, ['quote_id' => 'required|uuid']);

            return $orders->confirm($store, $actor, strtolower($data['quote_id']));
        }, checkout: true, write: true, created: true);
    }

    public function cancel(Request $request, string $slug, string $order)
    {
        return $this->run($request, $slug, function ($orders, $store, $actor) use ($request, $order) {
            $data = $this->validateFields($request, ['client_request_id' => 'required|uuid', 'revision' => 'required|string|regex:/^[0-9a-f]{64}$/D']);
            $data['client_request_id'] = strtolower($data['client_request_id']);

            return $orders->cancel($store, $actor, (int) $order, $data);
        }, write: true);
    }

    private function run(Request $request, string $slug, Closure $callback, bool $checkout = false, bool $write = false, bool $created = false, bool $location = false)
    {
        if (! CustomerSessions::tokenMatches((string) $request->bearerToken(), (string) $request->header('X-Store-ID'))) {
            throw new TenantAccessDenied('customer_session_invalid', 401);
        }

        return app(StorefrontAccess::class)->run($request, $slug, function ($store, $settings) use ($request, $callback, $checkout, $created, $location) {
            if (! config('platform.storefront_orders_enabled') && ! ($location && config('platform.storefront_profile_enabled'))) {
                throw new TenantAccessDenied('customer_orders_unavailable', 503);
            }
            if ($checkout && (! config('platform.storefront_checkout_enabled') || ! config('platform.storefront_collections_enabled')
                || ! $settings->checkout_enabled || ! $settings->cod_enabled || $store->currency !== 'ILS')) {
                throw new TenantAccessDenied('customer_checkout_unavailable', 503);
            }
            $current = app(CustomerSessions::class)->current($request, $store);
            $actor = User::findOrFail($current['user']['id']);
            $payload = $callback(app(CustomerOrders::class), $store, $actor);

            return response()->json(['schema_version' => 1, 'store' => PublicStoreRead::identity($store), 'user_id' => (int) $actor->id] + $payload,
                $created && array_key_exists('replayed', $payload) && ! $payload['replayed'] ? 201 : 200);
        }, customer: true, write: $write);
    }

    private function validateFields(Request $request, array $rules): array
    {
        if (array_diff(array_keys($request->all()), [...array_keys($rules), 'store_id', 'store_uuid', 'tenant_id', 'organization_id', 'organization_uuid'])) {
            throw ValidationException::withMessages(['request' => ['Unsupported customer order fields.']]);
        }

        return $request->validate($rules);
    }
}
