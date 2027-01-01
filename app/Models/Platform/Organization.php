<?php

namespace App\Models\Platform;

use Illuminate\Database\Eloquent\Relations\HasMany;

class Organization extends PlatformModel
{
    protected $fillable = ['name', 'billing_email', 'status', 'new_store_plan_id', 'preferred_business_type'];

    public function stores(): HasMany
    {
        return $this->hasMany(Store::class);
    }
}
