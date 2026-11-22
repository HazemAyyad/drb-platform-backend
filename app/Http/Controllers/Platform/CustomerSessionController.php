<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Services\Storefront\CustomerSessions;
use App\Services\Storefront\PublicStoreRead;
use App\Services\Storefront\StorefrontAccess;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class CustomerSessionController extends Controller
{
    public function handle(Request $request, string $slug, string $action, StorefrontAccess $access, CustomerSessions $sessions)
    {
        if (in_array($action, ['login', 'register'], true)) {
            if ($request->bearerToken()) {
                throw new TenantAccessDenied('customer_guest_required', 401);
            }
        } elseif (! CustomerSessions::tokenMatches((string) $request->bearerToken(), (string) $request->header('X-Store-ID'))) {
            throw new TenantAccessDenied('customer_session_invalid', 401);
        }

        return $access->run($request, $slug, function ($store) use ($request, $sessions, $action) {
            $identity = ['schema_version' => 1, 'store' => PublicStoreRead::identity($store)];
            if ($action === 'register') {
                $sessions->register($request);

                return response()->json($identity + ['registered' => true], 201);
            }
            if ($action === 'login') {
                return response()->json($identity + $sessions->login($request, $store));
            }
            $current = $sessions->current($request, $store);
            if ($action === 'logout') {
                DB::table('online_store_customer_sessions')->where('id', $current['session_id'])->where('store_uuid', $store->id)->delete();

                return response()->json($identity + ['logged_out' => true]);
            }
            unset($current['session_id']);

            return response()->json($identity + $current);
        }, customer: true, write: $action !== 'me');
    }
}
