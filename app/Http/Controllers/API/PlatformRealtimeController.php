<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Tenancy\Operations\OperationFailed;
use App\Tenancy\Runtime\RealtimeChannels;
use App\Tenancy\TenantAccessDenied;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;

final class PlatformRealtimeController extends Controller
{
    public function handle(Request $request)
    {
        $context = app(TenantContext::class);
        abort_unless($context->active() && $context->support() === null, 403);
        $channels = app(RealtimeChannels::class);
        $storeId = $context->store()->id;
        $actor = $context->membership()->platform_user_id;
        $binding = $context->token()->id;
        try {
            if ($request->isMethod('post')) {
                $data = $request->validate(['channel_name' => 'required|string|max:164', 'socket_id' => 'required|string|max:41']);
                $body = $channels->authorize($storeId, 'admin', $actor, $binding, $data['channel_name'], $data['socket_id']);
            } else {
                $body = ['store_id' => $storeId, 'realtime' => $channels->descriptor($storeId, 'admin', $actor, $binding)];
            }
        } catch (OperationFailed) {
            throw new TenantAccessDenied('realtime_unavailable', 503);
        }

        return response()->json($body)->header('X-Store-ID', $storeId)->header('Cache-Control', 'no-store');
    }
}
