<?php

namespace App\Models\Platform;

class PlatformSession extends PlatformModel
{
    protected $guarded = [];

    protected $hidden = ['token_hash', 'user_version'];

    protected $casts = ['expires_at' => 'immutable_datetime', 'revoked_at' => 'immutable_datetime',
        'last_active_at' => 'immutable_datetime', 'remember' => 'boolean'];
}
