<?php

namespace App\Tenancy;

use App\Models\Platform\PlatformSession;
use App\Models\Platform\PlatformUser;
use App\Models\Platform\StoreAccessToken;
use App\Models\Platform\StoreMembership;
use App\Services\Platform\CentralIdentity;
use Carbon\CarbonInterface;

final class StoreTokenIssuer
{
    public function issue(PlatformUser $actor, StoreMembership $membership, ?PlatformSession $session = null): string
    {
        $membership = $membership->fresh(['user', 'store.organization']);
        if (! $membership || $actor->id !== $membership->platform_user_id) {
            throw new TenantAccessDenied('store_access_denied');
        }
        app(StoreResolver::class)->requireMembership($membership);
        if ($session && $session->platform_user_id !== $actor->id) {
            throw new TenantAccessDenied('store_access_denied');
        }
        // Unbound internal grants retain their existing short lifetime.
        $expires = $session ? $this->expiresForSession($session) : now()->addHour();
        $secret = bin2hex(random_bytes(32));
        $token = StoreAccessToken::create([
            'platform_user_id' => $actor->id, 'store_id' => $membership->store_id,
            'membership_id' => $membership->id, 'membership_version' => $membership->auth_version,
            'platform_session_id' => $session?->id,
            'token_hash' => hash('sha256', $secret), 'expires_at' => $expires,
        ]);

        return 'rtp_'.$token->id.'.'.$secret;
    }

    public function expiresForSession(PlatformSession $session): CarbonInterface
    {
        app(CentralIdentity::class)->requireSession($session);

        return now()->addDays($session->remember ? 30 : 7)->min($session->expires_at);
    }
}
