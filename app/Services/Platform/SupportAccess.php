<?php

namespace App\Services\Platform;

use App\Models\Platform\PlatformSession;
use App\Models\Platform\Store;
use App\Models\Platform\StoreAccessToken;
use App\Models\Platform\SupportAccessSession;
use App\Tenancy\StoreResolver;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Support\Facades\DB;

final class SupportAccess
{
    public function requireSession(StoreAccessToken $token): SupportAccessSession
    {
        $support = SupportAccessSession::find($token->support_session_id);
        if ($support && ! $support->ended_at && $support->expires_at->isPast()) {
            DB::connection('platform')->transaction(function () use ($support): void {
                $support->update(['ended_at' => $support->expires_at]);
                app(PlatformAudit::class)->record('support.expired', $support, null,
                    ['store_id' => $support->store_id], $support->platform_user_id);
            });
        }
        $parent = PlatformSession::find($token->platform_session_id);
        $actor = $parent ? app(CentralIdentity::class)->requireSession($parent) : null;
        if (! $support || ! $actor?->canManagePlatform() || $support->ended_at || $support->expires_at->isPast()
            || $token->expires_at->isPast() || $support->store_id !== $token->store_id
            || $support->platform_user_id !== $actor->id || $token->platform_user_id !== $actor->id
            || $support->platform_session_id !== $parent->id || (! $support->read_only && ! $actor->can_write_support)) {
            throw new TenantAccessDenied('support_session_unavailable', 401);
        }
        app(StoreResolver::class)->requireStore(Store::findOrFail($support->store_id));

        return $support;
    }

    public function create(PlatformApiContext $context, Store $store, string $reason): array
    {
        if (! $context->user->canManagePlatform()) {
            throw new TenantAccessDenied('super_admin_required');
        }
        app(StoreResolver::class)->requireStore($store);

        return DB::connection('platform')->transaction(function () use ($context, $store, $reason) {
            $parent = PlatformSession::whereKey($context->session->id)->lockForUpdate()->firstOrFail();
            app(CentralIdentity::class)->requireSession($parent);
            StoreAccessToken::where('platform_session_id', $parent->id)->delete();
            SupportAccessSession::where('platform_session_id', $parent->id)->whereNull('ended_at')->update(['ended_at' => now()]);
            $expires = now()->addMinutes(15)->min($parent->expires_at);
            $support = SupportAccessSession::create(['platform_user_id' => $context->user->id, 'platform_session_id' => $parent->id,
                'store_id' => $store->id, 'reason' => $reason, 'read_only' => true, 'expires_at' => $expires]);
            $secret = bin2hex(random_bytes(32));
            $token = StoreAccessToken::create(['platform_user_id' => $context->user->id, 'store_id' => $store->id,
                'support_session_id' => $support->id, 'platform_session_id' => $parent->id,
                'token_hash' => hash('sha256', $secret), 'expires_at' => $expires]);
            app(PlatformAudit::class)->record('support.started', $support, null, ['store_id' => $store->id, 'reason' => $reason, 'read_only' => true]);

            return ['support' => $support, 'store_token' => 'rtp_'.$token->id.'.'.$secret,
                'banner' => 'جلسة دعم مؤقتة — للقراءة فقط'];
        });
    }

    public function own(PlatformApiContext $context, string $id): SupportAccessSession
    {
        $support = SupportAccessSession::where('platform_user_id', $context->user->id)
            ->where('platform_session_id', $context->session->id)->find($id);
        if (! $support || ! $context->user->canManagePlatform() || $support->ended_at || $support->expires_at->isPast()) {
            throw new TenantAccessDenied('support_session_unavailable', 404);
        }

        return $support;
    }
}
