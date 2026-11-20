<?php

namespace App\Models\Platform;

use Laravel\Sanctum\Contracts\HasAbilities;

class StoreAccessToken extends PlatformModel implements HasAbilities
{
    protected $table = 'platform_personal_access_tokens';

    protected $fillable = ['platform_user_id', 'store_id', 'membership_id', 'membership_version', 'token_hash', 'expires_at', 'last_used_at', 'platform_session_id', 'support_session_id'];

    protected $hidden = ['token_hash'];

    protected $casts = ['expires_at' => 'immutable_datetime', 'last_used_at' => 'immutable_datetime'];

    public function can($ability): bool
    {
        // Operational authorization still comes from the bound local user's
        // role/permissions; this token grants only the tenant-admin context.
        return $ability === 'tenant-admin';
    }

    public function cant($ability): bool
    {
        return ! $this->can($ability);
    }
}
