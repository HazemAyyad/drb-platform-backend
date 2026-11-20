<?php

namespace App\Tenancy;

use App\Models\Platform\PlatformUser;
use App\Models\Platform\StoreAccessToken;
use App\Models\Platform\StoreMembership;

final class StoreTokenIssuer
{
    public function issue(PlatformUser $actor, StoreMembership $membership): string
    {
        $membership = $membership->fresh(['user', 'store.organization']);
        if (! $membership || $actor->id !== $membership->platform_user_id) {
            throw new TenantAccessDenied('store_access_denied');
        }
        app(StoreResolver::class)->requireMembership($membership);
        $secret = bin2hex(random_bytes(32));
        $token = StoreAccessToken::create([
            'platform_user_id' => $actor->id, 'store_id' => $membership->store_id,
            'membership_id' => $membership->id, 'membership_version' => $membership->auth_version,
            'token_hash' => hash('sha256', $secret), 'expires_at' => now()->addMinutes(60),
        ]);

        return 'rtp_'.$token->id.'.'.$secret;
    }
}
