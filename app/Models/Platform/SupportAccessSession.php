<?php

namespace App\Models\Platform;

class SupportAccessSession extends PlatformModel
{
    protected $guarded = [];

    protected $casts = ['read_only' => 'boolean', 'expires_at' => 'immutable_datetime', 'ended_at' => 'immutable_datetime'];
}
