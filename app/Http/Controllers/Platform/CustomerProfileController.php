<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Storefront\CustomerProfile;
use App\Services\Storefront\CustomerSessions;
use App\Services\Storefront\PublicStoreRead;
use App\Services\Storefront\StorefrontAccess;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class CustomerProfileController extends Controller
{
    public function handle(Request $request, string $slug, ?string $address = null, ?string $action = null)
    {
        if (! CustomerSessions::tokenMatches((string) $request->bearerToken(), (string) $request->header('X-Store-ID'))) {
            throw new TenantAccessDenied('customer_session_invalid', 401);
        }

        return app(StorefrontAccess::class)->run($request, $slug, function ($store) use ($request, $address, $action) {
            if (! config('platform.storefront_profile_enabled')) {
                throw new TenantAccessDenied('customer_profile_unavailable', 503);
            }
            $current = app(CustomerSessions::class)->current($request, $store);
            $actor = User::findOrFail($current['user']['id']);
            $service = app(CustomerProfile::class);
            $profile = $request->is('*/profile');
            $phone = 'string|max:32|regex:/^\+?[0-9 ()-]{6,32}$/D';
            $version = 'required|string|regex:/^[0-9a-f]{64}$/D';
            $rules = match (true) {
                $request->isMethod('get') => [],
                $profile => ['name' => 'required|string|min:1|max:160', 'email' => 'required|string|email|max:254',
                    'phone' => 'required|'.$phone, 'sub_phone' => 'present|nullable|'.$phone,
                    'revision' => $version, 'current_password' => 'nullable|string|max:128'],
                $request->isMethod('delete') || $action === 'default' => ['revision' => $version],
                default => ['label' => 'required|string|min:1|max:100', 'city_id' => 'required|integer|min:1',
                    'shiply_city_id' => 'sometimes|nullable|integer|min:1', 'shiply_village_id' => 'sometimes|nullable|integer|min:1',
                    'street_address' => 'required|string|min:5|max:500', 'phone' => 'present|nullable|'.$phone,
                    'is_default' => 'required|boolean', ...($address === null ? ['client_request_id' => 'required|uuid'] : ['revision' => $version])],
            };
            if (array_diff(array_keys($request->all()), [...array_keys($rules), 'store_id', 'store_uuid', 'tenant_id', 'organization_id', 'organization_uuid'])) {
                throw ValidationException::withMessages(['request' => ['Unsupported customer profile fields.']]);
            }
            foreach (['name', 'email', 'phone', 'sub_phone', 'label', 'street_address'] as $key) {
                if (is_string($request->input($key))) {
                    $value = trim($request->input($key));
                    $request->merge([$key => in_array($key, ['phone', 'sub_phone'], true) && $value === '' ? null : ($key === 'email' ? mb_strtolower($value) : $value)]);
                }
            }
            $data = $request->validate($rules);
            if (isset($data['client_request_id'])) {
                $data['client_request_id'] = strtolower($data['client_request_id']);
            }
            $payload = match (true) {
                $request->isMethod('get') => $service->snapshot($actor),
                $profile => $service->updateProfile($store, $actor, (int) $current['session_id'], $data),
                $address === null => $service->createAddress($store, $actor, $data),
                $request->isMethod('delete') => $service->deleteAddress($actor, (int) $address, $data['revision']),
                $action === 'default' => $service->makeDefault($actor, (int) $address, $data['revision']),
                default => $service->updateAddress($actor, (int) $address, $data),
            };

            return response()->json(['schema_version' => 1, 'store' => PublicStoreRead::identity($store), 'user_id' => (int) $actor->id] + $payload,
                isset($payload['replayed']) && ! $payload['replayed'] ? 201 : 200);
        }, customer: true, write: ! $request->isMethod('get'));
    }
}
