<?php

namespace App\Models\Platform;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Subscription extends PlatformModel
{
    protected $fillable = ['store_id', 'plan_id', 'status', 'starts_at', 'ends_at'];

    protected $casts = ['starts_at' => 'date', 'ends_at' => 'date'];

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }
}
