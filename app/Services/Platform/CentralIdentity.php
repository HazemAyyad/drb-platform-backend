<?php

namespace App\Services\Platform;

use App\Models\Platform\PlatformSession;
use App\Models\Platform\PlatformUser;
use App\Models\Platform\StoreAccessToken;
use App\Models\Platform\SupportAccessSession;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Support\Facades\DB;

final class CentralIdentity
{
    public function issue(PlatformUser $user, bool $remember = false): array
    {
        if ($user->status !== 'active') {
            throw new TenantAccessDenied('account_unavailable', 401);
        }
        $secret = bin2hex(random_bytes(32));
        $session = PlatformSession::create(['platform_user_id' => $user->id, 'user_version' => $user->auth_version,
            'token_hash' => hash('sha256', $secret), 'remember' => $remember,
            'last_active_at' => now(), 'expires_at' => now()->addDays($remember ? 30 : 7)]);

        return ['token' => 'rps_'.$session->id.'.'.$secret, 'session' => $session];
    }

    public function authenticate(?string $bearer): array
    {
        if (! preg_match('/^rps_([a-f0-9-]{36})\.([a-f0-9]{64})$/D', (string) $bearer, $parts)) {
            throw new TenantAccessDenied('platform_token_required', 401);
        }
        $session = PlatformSession::find($parts[1]);
        if (! $session || ! hash_equals($session->token_hash, hash('sha256', $parts[2]))) {
            throw new TenantAccessDenied('platform_token_invalid', 401);
        }

        return [$this->requireSession($session), $session];
    }

    public function requireSession(PlatformSession $session): PlatformUser
    {
        $user = PlatformUser::find($session->platform_user_id);
        if ($session->revoked_at || $session->expires_at->isPast() || ! $user || $user->status !== 'active'
            || $session->user_version !== $user->auth_version) {
            throw new TenantAccessDenied('platform_session_expired', 401);
        }

        return $user;
    }

    /** Explicit foreground activity only. Tenant/background polling merely validates. */
    public function touch(PlatformSession $session): PlatformSession
    {
        return DB::connection('platform')->transaction(function () use ($session) {
            $current = PlatformSession::lockForUpdate()->findOrFail($session->id);
            $this->requireSession($current);
            $current->forceFill(['last_active_at' => now(),
                'expires_at' => now()->addDays($current->remember ? 30 : 7)])->save();

            return $current;
        });
    }

    public function logout(PlatformSession $session): void
    {
        DB::connection('platform')->transaction(function () use ($session): void {
            $session->update(['revoked_at' => now()]);
            SupportAccessSession::where('platform_session_id', $session->id)->whereNull('ended_at')->update(['ended_at' => now()]);
            StoreAccessToken::where('platform_session_id', $session->id)->delete();
            app(PlatformAudit::class)->record('identity.logout', $session);
        });
    }
}
