<?php

namespace App\Models\Platform;

class StoreBranding extends PlatformModel
{
    protected $guarded = [];

    protected $casts = ['customized' => 'boolean', 'version' => 'integer'];
}
