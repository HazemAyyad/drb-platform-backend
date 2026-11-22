<?php

namespace App\Models\Platform;

class StoreAppEvent extends PlatformModel
{
    protected $guarded = [];

    protected $casts = ['metadata' => 'array'];
}
