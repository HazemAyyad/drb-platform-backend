<?php

namespace App\Http\Controllers\Platform;

use App\Models\Store\StoreUser;
use App\Services\Storefront\CustomerSessions;
use App\Services\Storefront\PublicStoreRead;
use App\Services\Storefront\StorefrontAccess;
use App\Services\Storefront\StorefrontEngagement;
use Illuminate\Http\Request;

final class StorefrontEngagementController
{
    public function __invoke(Request $request, string $slug)
    {
        $customer = $request->is('api/platform/customer/*');
        if ($customer) {
            abort_unless(CustomerSessions::tokenMatches((string) $request->bearerToken(), (string) $request->header('X-Store-ID')), 401);
        }

        return app(StorefrontAccess::class)->run($request, $slug, function ($store) use ($request, $customer) {
            abort_unless(config('platform.storefront_engagement_enabled') && config('platform.storefront_home_enabled'), 503);
            $user = null;
            if ($customer) {
                $current = app(CustomerSessions::class)->current($request, $store);
                $user = StoreUser::query()->findOrFail($current['user']['id']);
            }
            $rules = $request->isMethod('get') ? [] : ['client_request_id' => 'required|uuid', 'event_receipt' => 'required|string|max:32768',
                'event_type' => 'required|in:home_view,banner_click,impression,click,dismiss', 'target_id' => 'nullable|integer|min:1|max:999999999999999',
                'section_ids' => 'sometimes|array|max:30', 'section_ids.*' => 'required|integer|min:1|distinct'];
            abort_if(array_diff(array_keys($request->all()), [...array_filter(array_keys($rules), fn ($key) => ! str_contains($key, '.')), 'store_id', 'store_uuid', 'tenant_id', 'organization_id', 'organization_uuid']), 422);
            $data = $request->validate($rules);
            $body = $request->isMethod('get') ? app(StorefrontEngagement::class)->read($request, $store, $user)
                : app(StorefrontEngagement::class)->record($request, $store, $user, $data);

            return response()->json(['schema_version' => 1, 'store' => PublicStoreRead::identity($store), 'user_id' => $user ? (int) $user->id : null] + $body);
        }, customer: $customer, write: $request->isMethod('post'), engagement: true);
    }
}
