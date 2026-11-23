<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\AdminNotification;
use App\Models\User;
use App\Services\OnlineStore\OnlineStoreNotificationService;
use App\Services\Storefront\CustomerNotificationDestination;
use App\Services\Storefront\CustomerSessions;
use App\Services\Storefront\PublicStoreRead;
use App\Services\Storefront\StorefrontAccess;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

final class CustomerToolsController extends Controller
{
    public function handle(Request $request, string $slug, ?string $notification = null)
    {
        if (! CustomerSessions::tokenMatches((string) $request->bearerToken(), (string) $request->header('X-Store-ID'))) {
            throw new TenantAccessDenied('customer_session_invalid', 401);
        }

        return app(StorefrontAccess::class)->run($request, $slug, function ($store) use ($request, $notification) {
            $notifications = $request->is('*/notifications*');
            abort_unless(config($notifications ? 'platform.storefront_notifications_enabled' : 'platform.storefront_account_enabled'), 503);
            $current = app(CustomerSessions::class)->current($request, $store);
            $actor = User::query()->findOrFail($current['user']['id']);
            $base = ['schema_version' => 1, 'store' => PublicStoreRead::identity($store), 'user_id' => (int) $actor->id];
            if ($notifications) {
                $this->fields($request, $request->isMethod('get') ? ['before_id' => 'nullable|integer|min:1'] : []);
                $query = AdminNotification::query()->where('recipient_user_id', $actor->id)
                    ->whereIn('type', app(OnlineStoreNotificationService::class)->storeTypes())
                    ->whereRaw("COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(data, '$._in_app_hidden')) AS CHAR), '0') NOT IN ('1','true')");
                if ($notification !== null) {
                    $row = (clone $query)->whereKey((int) $notification)->firstOrFail();
                    if (! $row->is_read) {
                        $row->forceFill(['is_read' => true, 'read_at' => now()])->save();
                    }

                    return response()->json($base + ['notification_id' => (int) $row->id, 'is_read' => true, 'destination' => app(CustomerNotificationDestination::class)->resolve((array) $row->data, $store, $actor), 'unread_count' => (clone $query)->where('is_read', false)->count()]);
                }
                $rows = (clone $query)->when($request->filled('before_id'), fn ($q) => $q->where('id', '<', (int) $request->input('before_id')))->orderByDesc('id')->limit(21)->get();
                $more = $rows->count() > 20;
                $rows = $rows->take(20);

                return response()->json($base + ['rows' => $rows->map(fn ($row) => ['id' => (int) $row->id, 'type' => $row->type, 'title' => (string) $row->title, 'body' => (string) $row->body, 'is_read' => (bool) $row->is_read, 'created_at' => $row->created_at?->toIso8601String(), 'destination' => app(CustomerNotificationDestination::class)->resolve((array) $row->data, $store, $actor)])->values(),
                    'next_before_id' => $more ? (int) $rows->last()->id : null, 'unread_count' => (clone $query)->where('is_read', false)->count()]);
            }
            if ($request->is('*/account/deactivate')) {
                $data = $this->fields($request, ['confirmed' => 'required|accepted', 'current_password' => 'required|string|max:128']);
                abort_unless(Hash::check($data['current_password'], $actor->password), 422);
                $actor->forceFill(['is_blocked' => true, 'fcm_token' => null])->save();
                DB::table('online_store_customer_sessions')->where('store_uuid', $store->id)->where('user_id', $actor->id)->delete();

                return response()->json($base + ['deactivated' => true]);
            }
            $data = $this->fields($request, ['current_password' => 'required|string|max:128', 'password' => 'required|string|min:8|max:128|confirmed|different:current_password', 'password_confirmation' => 'required|string|max:128']);
            abort_unless(Hash::check($data['current_password'], $actor->password), 422);
            $actor->forceFill(['password' => Hash::make($data['password'])])->save();
            DB::table('online_store_customer_sessions')->where('store_uuid', $store->id)->where('user_id', $actor->id)->delete();

            return response()->json($base + ['password_changed' => true, 'reauthenticate' => true]);
        }, customer: true, write: ! $request->isMethod('get'));
    }

    private function fields(Request $request, array $rules): array
    {
        abort_if(array_diff(array_keys($request->all()), [...array_keys($rules), 'store_id', 'store_uuid', 'tenant_id', 'organization_id', 'organization_uuid']), 422);

        return $request->validate($rules);
    }
}
