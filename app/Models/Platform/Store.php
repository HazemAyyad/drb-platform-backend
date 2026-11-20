<?php

namespace App\Models\Platform;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Store extends PlatformModel
{
    protected $fillable = ['organization_id', 'name', 'slug', 'business_type', 'timezone', 'currency'];

    protected $hidden = ['database_name'];

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }
}
