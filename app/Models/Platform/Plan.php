<?php

namespace App\Models\Platform;

use Illuminate\Database\Eloquent\Relations\HasMany;

class Plan extends PlatformModel
{
    protected $fillable = ['name', 'code', 'price_minor', 'currency', 'billing_interval', 'is_active'];

    protected $casts = ['is_active' => 'boolean', 'price_minor' => 'integer'];

    public function features(): HasMany
    {
        return $this->hasMany(PlanFeature::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }
}
