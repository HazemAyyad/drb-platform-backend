<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Services\Storefront\CustomerSessions;
use App\Services\Storefront\PublicStoreRead;
use App\Services\Storefront\StorefrontAccess;
use App\Tenancy\Operations\OperationFailed;
use App\Tenancy\Runtime\RealtimeChannels;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Http\Request;

final class CustomerRealtimeController extends Controller
{
    public function handle(Request $request, string $slug)
    {
        return app(StorefrontAccess::class)->run($request, $slug, function ($store) use ($request) {
            $user = app(CustomerSessions::class)->current($request, $store)['user'];
            $binding = hash('sha256', $request->bearerToken());
            $channels = app(RealtimeChannels::class);
            if ($request->isMethod('post')) {
                $data = $request->validate(['channel_name' => 'required|string|max:164', 'socket_id' => 'required|string|max:41']);

                try {
                    return response()->json(['schema_version' => 1, 'store' => PublicStoreRead::identity($store),
                        'user_id' => $user['id']] + $channels->authorize($store->id, 'customer', (string) $user['id'], $binding, $data['channel_name'], $data['socket_id']));
                } catch (OperationFailed) {
                    throw new TenantAccessDenied('realtime_unavailable', 503);
                }
            }

            try {
                $descriptor = $channels->descriptor($store->id, 'customer', (string) $user['id'], $binding);
            } catch (OperationFailed) {
                throw new TenantAccessDenied('realtime_unavailable', 503);
            }

            return response()->json(['schema_version' => 1, 'store' => PublicStoreRead::identity($store),
                'user_id' => $user['id'], 'realtime' => $descriptor]);
        }, customer: true, write: $request->isMethod('post'));
    }
}
