<?php

namespace App\Services\Platform;

use App\Models\EmployeeDetail;
use App\Models\Platform\PlatformUser;
use App\Models\Platform\Store;
use App\Models\Platform\StoreAccessToken;
use App\Models\Platform\StoreInvitation;
use App\Models\Platform\StoreMembership;
use App\Models\Platform\SupportAccessSession;
use App\Models\User;
use App\Tenancy\Operations\StoreOperationLock;
use App\Tenancy\Operations\TenantExecution;
use App\Tenancy\Runtime\AccountMail;
use App\Tenancy\StoreResolver;
use App\Tenancy\StoreTokenIssuer;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;

final class StoreIdentity
{
    public function member(PlatformUser $user, string $storeId, bool $owner = false): StoreMembership
    {
        $membership = StoreMembership::where('store_id', $storeId)->where('platform_user_id', $user->id)->first();
        if (! $membership || ($owner && $membership->role !== 'owner')) {
            throw new TenantAccessDenied('store_membership_required');
        }
        app(StoreResolver::class)->requireMembership($membership);

        return $membership;
    }

    public function switchStore(PlatformApiContext $context, string $storeId): string
    {
        return app(StoreOperationLock::class)->run($storeId, function () use ($context, $storeId) {
            return DB::connection('platform')->transaction(function () use ($context, $storeId) {
                // Serialize switches from the same device/session across stores.
                $session = $context->session->newQuery()->lockForUpdate()->findOrFail($context->session->id);
                app(CentralIdentity::class)->requireSession($session);
                $membership = $this->member($context->user, $storeId);
                app(CentralIdentity::class)->touch($session);
                StoreAccessToken::where('platform_session_id', $session->id)->delete();
                SupportAccessSession::where('platform_session_id', $session->id)->whereNull('ended_at')->update(['ended_at' => now()]);
                $plain = app(StoreTokenIssuer::class)->issue($context->user, $membership);
                $id = substr(explode('.', $plain)[0], 4);
                StoreAccessToken::findOrFail($id)->update(['platform_session_id' => $session->id]);
                app(PlatformAudit::class)->record('identity.store_switched', $membership, null, ['store_id' => $storeId, 'session_id' => $session->id]);

                return $plain;
            });
        });
    }

    /** Extend only this device's existing shop grant; never recreate revoked grants. */
    public function renewStore(PlatformApiContext $context, string $storeId, string $bearer): StoreAccessToken
    {
        if (! preg_match('/^rtp_([a-f0-9-]{36})\.([a-f0-9]{64})$/D', $bearer, $parts)) {
            throw new TenantAccessDenied('store_token_invalid', 401);
        }

        return app(StoreOperationLock::class)->run($storeId, function () use ($context, $storeId, $parts) {
            return DB::connection('platform')->transaction(function () use ($context, $storeId, $parts) {
                $session = $context->session->newQuery()->lockForUpdate()->findOrFail($context->session->id);
                app(CentralIdentity::class)->requireSession($session);
                $token = StoreAccessToken::lockForUpdate()->find($parts[1]);
                if (! $token || ! hash_equals($token->token_hash, hash('sha256', $parts[2]))
                    || $token->platform_session_id !== $session->id || $token->store_id !== $storeId
                    || $token->platform_user_id !== $context->user->id || $token->support_session_id !== null) {
                    throw new TenantAccessDenied('store_token_revoked', 401);
                }
                $membership = $this->member($context->user, $storeId);
                if ($token->membership_id !== $membership->id || $token->membership_version !== $membership->auth_version) {
                    throw new TenantAccessDenied('store_token_revoked', 401);
                }
                $session = app(CentralIdentity::class)->touch($session);
                // The authenticated central session permits recovery after the
                // short shop token expires, but still bounds the renewed expiry.
                $token->expires_at = now()->addHour()->min($session->expires_at);
                $token->save();

                return $token;
            });
        });
    }

    public function invite(PlatformUser $actor, string $storeId, string $email, string $role): array
    {
        return app(StoreOperationLock::class)->run($storeId, function () use ($actor, $storeId, $email, $role) {
            $this->member($actor, $storeId, true);
            if (! in_array($role, ['manager', 'employee'], true)) {
                throw new TenantAccessDenied('invalid_invitation_role', 422);
            }
            $email = strtolower(trim($email));
            if (StoreInvitation::where('store_id', $storeId)->where('email', $email)->whereIn('status', ['pending', 'accepting'])->where('expires_at', '>', now())->exists()) {
                throw new TenantAccessDenied('invitation_already_pending', 409);
            }
            $secret = bin2hex(random_bytes(32));
            $invite = DB::connection('platform')->transaction(function () use ($actor, $storeId, $email, $role, $secret) {
                $invite = StoreInvitation::create(['store_id' => $storeId, 'invited_by' => $actor->id, 'email' => $email,
                    'role' => $role, 'token_hash' => hash('sha256', $secret), 'expires_at' => now()->addHours(48)]);
                if (app(AccountMail::class)->ready()) {
                    $invite->update(['encrypted_mail_token' => Crypt::encryptString($secret)]);
                }
                app(PlatformAudit::class)->record('identity.invited', $invite, null, ['store_id' => $storeId, 'role' => $role]);

                return $invite;
            });

            return ['invitation' => $invite->only(['id', 'store_id', 'email', 'role', 'expires_at']), 'invitation_token' => $secret];
        });
    }

    public function accept(string $inviteId, string $secret, array $data, ?PlatformUser $authenticated): StoreMembership
    {
        $invite = StoreInvitation::find($inviteId);
        if (! $invite || ! preg_match('/^[a-f0-9]{64}$/D', $secret) || ! hash_equals($invite->token_hash, hash('sha256', $secret))) {
            throw new TenantAccessDenied('invitation_invalid', 404);
        }

        return app(StoreOperationLock::class)->run($invite->store_id, function () use ($invite, $data, $authenticated) {
            $invite->refresh();
            if (! in_array($invite->status, ['pending', 'accepting'], true) || $invite->expires_at->isPast()) {
                throw new TenantAccessDenied('invitation_unavailable', 409);
            }
            // The issuer must still own the store when acceptance completes.
            $this->member(PlatformUser::findOrFail($invite->invited_by), $invite->store_id, true);
            $user = DB::connection('platform')->transaction(function () use ($invite, $authenticated, $data) {
                $user = PlatformUser::where('email', $invite->email)->lockForUpdate()->first();
                if ($user) {
                    if (! $authenticated || $authenticated->id !== $user->id || $user->is_super_admin || $user->status !== 'active') {
                        throw new TenantAccessDenied('invited_account_login_required', 401);
                    }
                } else {
                    if ($authenticated || empty($data['name']) || empty($data['password'])) {
                        throw new TenantAccessDenied('new_account_details_required', 422);
                    }
                    $user = PlatformUser::create(['name' => $data['name'], 'email' => $invite->email, 'password' => $data['password'], 'status' => 'active']);
                }
                if (($invite->accepted_by && $invite->accepted_by !== $user->id)
                    || StoreMembership::where('store_id', $invite->store_id)->where('platform_user_id', $user->id)->exists()) {
                    throw new TenantAccessDenied('membership_already_exists', 409);
                }
                $invite->update(['status' => 'accepting', 'accepted_by' => $user->id]);

                return $user;
            });
            // The invitation secret proves this new account's enrollment.
            // Scope the projection to that principal even under a real web
            // request (where runningInConsole is false). No session is issued.
            app(PlatformApiContext::class)->user = $user;
            $store = Store::findOrFail($invite->store_id);
            $localId = app(TenantExecution::class)->run($store, function ($connection) use ($invite, $user) {
                return $connection->transaction(function () use ($invite, $user) {
                    $type = $invite->role === 'employee' ? 'employee' : 'admin';
                    $local = $invite->tenant_user_id ? User::find($invite->tenant_user_id) : null;
                    if (! $local) {
                        if (User::withTrashed()->where('email', $user->email)->exists()) {
                            throw new TenantAccessDenied('local_identity_requires_review', 409);
                        }
                        $local = User::create(['name' => $user->name, 'email' => $user->email, 'type' => $type,
                            'password' => Hash::make(bin2hex(random_bytes(32))), 'is_blocked' => false]);
                        // Persist the claim before tenant commit: a retry can
                        // recover either a committed projection or a missing ID.
                        $invite->update(['tenant_user_id' => $local->id]);
                    }
                    if ($local->email !== $user->email || $local->type !== $type || $local->is_blocked) {
                        throw new TenantAccessDenied('local_identity_requires_review', 409);
                    }
                    if ($type === 'employee') {
                        EmployeeDetail::firstOrCreate(['user_id' => $local->id], ['is_suspended' => false]);
                    }

                    return $local->id;
                });
            });

            return DB::connection('platform')->transaction(function () use ($invite, $user, $localId) {
                $membership = StoreMembership::create(['store_id' => $invite->store_id, 'platform_user_id' => $user->id,
                    'tenant_user_id' => $localId, 'role' => $invite->role, 'status' => 'active']);
                $invite->update(['status' => 'accepted', 'accepted_at' => now(), 'encrypted_mail_token' => null]);
                app(PlatformAudit::class)->record('identity.invitation_accepted', $invite, null,
                    ['store_id' => $invite->store_id, 'platform_user_id' => $user->id, 'membership_id' => $membership->id]);

                return $membership;
            });
        });
    }

    public function checkInvitation(string $id, string $secret, ?PlatformUser $user): StoreInvitation
    {
        $invite = StoreInvitation::find($id);
        if (! $invite || ! preg_match('/^[a-f0-9]{64}$/D', $secret)
            || ! hash_equals($invite->token_hash, hash('sha256', $secret))
            || ! in_array($invite->status, ['pending', 'accepting'], true) || $invite->expires_at->isPast()
            || ($user && strcasecmp($user->email, $invite->email) !== 0)) {
            throw new TenantAccessDenied('invitation_invalid', 404);
        }

        return $invite;
    }
}
