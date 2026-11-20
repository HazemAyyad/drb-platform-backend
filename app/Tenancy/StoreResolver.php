<?php

namespace App\Tenancy;

use App\Models\Platform\OrganizationMembership;
use App\Models\Platform\PlatformSession;
use App\Models\Platform\Store;
use App\Models\Platform\StoreAccessToken;
use App\Models\Platform\StoreMembership;
use App\Models\Platform\Subscription;
use App\Services\Platform\CentralIdentity;

final class StoreResolver
{
    public function requireMembership(StoreMembership $membership): Store
    {
        $user = $membership->user;
        $store = $membership->store;
        if ($membership->status !== 'active' || ! $user || $user->status !== 'active' || $user->is_super_admin
            || ! in_array($membership->role, ['owner', 'manager', 'employee'], true)
            || ! $store || $store->status !== 'active' || $store->organization?->status !== 'active') {
            throw new TenantAccessDenied('store_access_denied');
        }
        $organizationMembership = OrganizationMembership::where('organization_id', $store->organization_id)
            ->where('platform_user_id', $user->id)->first();
        if ($organizationMembership && $organizationMembership->status !== 'active') {
            throw new TenantAccessDenied('organization_membership_unavailable');
        }

        return $this->requireStore($store);
    }

    public function requireStore(Store $store): Store
    {
        if ($store->status !== 'active' || $store->organization?->status !== 'active') {
            throw new TenantAccessDenied('store_access_denied');
        }
        $date = now($store->timezone)->toDateString();
        $subscriptions = Subscription::query()->where('store_id', $store->id)
            ->whereIn('status', ['active', 'trial'])->where('starts_at', '<=', $date)
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>=', $date))->limit(2)->get();
        if ($subscriptions->count() !== 1) {
            throw new TenantAccessDenied('subscription_unavailable');
        }

        return $store;
    }

    public function fromToken(StoreAccessToken $token): StoreMembership
    {
        if ($token->platform_session_id) {
            $session = PlatformSession::find($token->platform_session_id);
            if (! $session || $session->platform_user_id !== $token->platform_user_id) {
                throw new TenantAccessDenied('platform_session_expired', 401);
            }
            app(CentralIdentity::class)->requireSession($session);
        }
        if ($token->expires_at->isPast()) {
            throw new TenantAccessDenied('store_token_expired', 401);
        }
        $membership = StoreMembership::query()->find($token->membership_id);
        if (! $membership || $membership->auth_version !== $token->membership_version
            || $membership->platform_user_id !== $token->platform_user_id || $membership->store_id !== $token->store_id) {
            throw new TenantAccessDenied('store_token_revoked', 401);
        }
        $this->requireMembership($membership);

        return $membership;
    }
}
