<?php

namespace App\Models\Platform;

class TenantOperationRun extends PlatformModel
{
    protected $guarded = [];

    protected $casts = ['details' => 'array', 'attempts' => 'integer', 'expires_at' => 'immutable_datetime',
        'restored_at' => 'immutable_datetime', 'pruned_at' => 'immutable_datetime',
        'started_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime'];
}
