<?php

namespace App\Tenancy\Runtime;

use App\Models\Platform\StoreAccessToken;
use App\Models\User;
use App\Services\Storefront\CustomerSessions;
use App\Services\Support\SupportAccessService;
use App\Tenancy\StoreResolver;
use App\Tenancy\Operations\OperationFailed;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Pusher\Pusher;

/** Best-effort invalidation only. No message, customer or conversation data. */
class SupportRealtime
{
    public function changed(string $storeId, int $customerId, string $source = 'online_store'): void
    {
        if (! config('platform_runtime.realtime_delivery_enabled') || ! config('platform_runtime.enabled')) {
            return;
        }
        // Called within the selected tenant transaction. Rollbacks discard the
        // callback; sender credentials are resolved only after the message commits.
        DB::connection()->afterCommit(function () use ($storeId, $customerId, $source) {
            try {
                $settings = app(IntegrationConnections::class)->require($storeId, 'pusher');
                $channels = $this->recipients($storeId, $customerId, $source);
                foreach (array_chunk($channels, 100) as $batch) {
                    $this->publish($settings, $batch, ['schema' => 1, 'store_id' => $storeId,
                        'event_id' => (string) Str::uuid(), 'type' => 'support.changed']);
                }
            } catch (\Throwable) {
                // A provider outage must not turn a committed message into a
                // failed send. Clients retain foreground polling/reconnect refresh.
            }
        });
    }

    public function recipients(string $storeId, int $customerId, string $source = 'online_store'): array
    {
        $context = app(TenantContext::class);
        if (! $context->active() || $context->store()->id !== $storeId || ! in_array($source, ['online_store', 'employee'], true)) {
            throw new OperationFailed('support_store_context_required');
        }
        $names = [];
        $channels = app(RealtimeChannels::class);
        $customer = User::find($customerId);
        if ($source === 'online_store' && app(CustomerSessions::class)->eligible($customer)) {
            $sessions = DB::table('online_store_customer_sessions')->where('store_uuid', $storeId)
                ->where('user_id', $customerId)->where('expires_at', '>', now())
                ->where('credential_hash', hash('sha256', $customer->password))->orderBy('id')->limit(100)->get();
            foreach ($sessions as $session) {
                $names[] = $channels->descriptor($storeId, 'customer', (string) $customerId, $session->token_hash)['channel'];
            }
        }
        foreach (StoreAccessToken::where('store_id', $storeId)->whereNull('support_session_id')
            ->where('expires_at', '>', now())->orderBy('id')->limit(100)->get() as $token) {
            try {
                $membership = app(StoreResolver::class)->fromToken($token);
                $user = User::find($membership->tenant_user_id);
                if (! $user || $user->is_blocked || ($user->type === 'employee' && (! $user->employee || $user->employee->is_suspended
                    || \App\Services\Platform\EmployeeAccountWorkspace::pending((int) $user->id)))) {
                    continue;
                }
                $allowed = $source === 'employee'
                    ? (int) $user->id === $customerId || app(SupportAccessService::class)->canManageEmployee($user)
                    : app(SupportAccessService::class)->canManageStore($user);
                if (! $allowed) {
                    continue;
                }
                $names[] = $channels->descriptor($storeId, 'admin', $token->platform_user_id, $token->id)['channel'];
            } catch (\Throwable) {
                // Revoked membership/session never receives even an invalidation.
            }
        }

        return array_values(array_unique($names));
    }

    protected function publish(array $settings, array $channels, array $payload): void
    {
        (new Pusher($settings['key'], $settings['secret'], $settings['app_id'],
            ['cluster' => $settings['cluster'], 'useTLS' => true, 'timeout' => 3, 'connect_timeout' => 2]))
            ->trigger($channels, 'rp-support-changed', $payload);
    }
}
