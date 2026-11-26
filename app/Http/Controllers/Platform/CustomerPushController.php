<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Services\Storefront\CustomerSessions;
use App\Services\Storefront\PublicStoreRead;
use App\Services\Storefront\StorefrontAccess;
use App\Tenancy\Operations\OperationFailed;
use App\Tenancy\Runtime\PushRegistry;
use App\Tenancy\Runtime\TaskRuns;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Http\Request;

final class CustomerPushController extends Controller
{
    public function handle(Request $request, string $slug)
    {
        abort_unless(config('platform_runtime.enabled'), 503);
        app(TaskRuns::class)->configured();

        return app(StorefrontAccess::class)->run($request, $slug, function ($store) use ($request) {
            $current = app(CustomerSessions::class)->current($request, $store);
            $rules = ['installation_id' => 'required|uuid'];
            if (! $request->isMethod('delete')) {
                $rules += ['application_id' => 'required|string|max:180',
                    'platform' => 'required|in:android,ios', 'token' => 'required|string|min:20|max:4096'];
            }
            $data = $request->validate($rules);
            if ($request->isMethod('delete')) {
                app(PushRegistry::class)->revoke($store->id, 'customer', (string) $current['user']['id'], $data['installation_id']);
                $id = null;
            } else {
                try {
                    $id = app(PushRegistry::class)->register($store->id, 'customer', (string) $current['user']['id'], hash('sha256', $request->bearerToken()), $data);
                } catch (OperationFailed) {
                    throw new TenantAccessDenied('push_registration_unavailable', 409);
                }
            }

            return response()->json(['schema_version' => 1, 'store' => PublicStoreRead::identity($store),
                'user_id' => $current['user']['id'], 'device_id' => $id, 'revoked' => $request->isMethod('delete')]);
        }, customer: true, write: true);
    }
}
