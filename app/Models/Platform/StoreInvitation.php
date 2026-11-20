<?php

namespace App\Models\Platform;

class StoreInvitation extends PlatformModel
{
    protected $guarded = [];

    protected $hidden = ['token_hash'];

    protected $casts = ['expires_at' => 'immutable_datetime', 'accepted_at' => 'immutable_datetime', 'tenant_user_id' => 'integer'];
}
