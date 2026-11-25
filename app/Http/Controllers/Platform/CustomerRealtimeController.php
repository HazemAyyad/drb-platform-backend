<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Services\Storefront\CustomerSessions;
use App\Services\Storefront\PublicStoreRead;
use App\Services\Storefront\StorefrontAccess;
use App\Tenancy\Runtime\RealtimeChannels;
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

                return response()->json($channels->authorize($store->id, 'customer', (string) $user['id'], $binding, $data['channel_name'], $data['socket_id']));
            }

            return response()->json(['schema_version' => 1, 'store' => PublicStoreRead::identity($store),
                'user_id' => $user['id'], 'realtime' => $channels->descriptor($store->id, 'customer', (string) $user['id'], $binding)]);
        }, customer: true, write: $request->isMethod('post'));
    }
}
