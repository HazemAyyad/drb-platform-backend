<?php

namespace App\Models\Platform;

class SubscriptionEvent extends PlatformModel
{
    protected $fillable = ['subscription_id', 'actor_id', 'action', 'changes'];

    protected $casts = ['changes' => 'array'];
}
