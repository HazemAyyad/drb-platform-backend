<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Services\Storefront\CustomerRecovery;
use App\Services\Storefront\PublicStoreRead;
use App\Services\Storefront\StorefrontAccess;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class CustomerRecoveryController extends Controller
{
    public function handle(Request $request, string $slug, string $action)
    {
        if ($request->bearerToken()) {
            throw new TenantAccessDenied('customer_guest_required', 401);
        }

        return app(StorefrontAccess::class)->run($request, $slug, function ($store) use ($request, $action) {
            if (! config('platform.storefront_recovery_enabled')) {
                throw new TenantAccessDenied('customer_recovery_unavailable', 503);
            }
            $rules = match ($action) {
                'request' => ['email' => 'required|string|email|max:254'],
                'verify' => ['email' => 'required|string|email|max:254', 'otp' => 'required|string|regex:/^[0-9]{6}$/D', 'client_request_id' => 'required|uuid'],
                'reset' => ['reset_proof' => 'required|string|max:110', 'password' => 'required|string|min:8|max:128|confirmed',
                    'password_confirmation' => 'required|string|max:128', 'client_request_id' => 'required|uuid'],
            };
            if (array_diff(array_keys($request->all()), [...array_keys($rules), 'store_id', 'store_uuid', 'tenant_id', 'organization_id', 'organization_uuid'])) {
                throw ValidationException::withMessages(['request' => ['Unsupported recovery fields.']]);
            }
            if (is_string($request->input('email'))) {
                $request->merge(['email' => mb_strtolower(trim($request->input('email')))]);
            }
            $data = $request->validate($rules);
            $service = app(CustomerRecovery::class);
            $ip = (string) $request->ip();
            if (isset($data['client_request_id'])) {
                $data['client_request_id'] = strtolower($data['client_request_id']);
            }
            $payload = match ($action) {
                'request' => $service->request($store, $data['email'], $ip),
                'verify' => $service->verify($store, $data['email'], $data['otp'], $data['client_request_id'], $ip),
                'reset' => $service->reset($store, $data, $ip),
            };

            return response()->json(['schema_version' => 1, 'store' => PublicStoreRead::identity($store)] + $payload);
        }, customer: true, write: true);
    }
}
