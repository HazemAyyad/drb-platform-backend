<?php

namespace App\Models\Platform;

class StoreAppRequest extends PlatformModel
{
    protected $guarded = [];

    protected $casts = ['details' => 'array', 'branding_snapshot' => 'array', 'version' => 'integer', 'latest_build_number' => 'integer'];

    public function store()
    {
        return $this->belongsTo(Store::class);
    }
}
