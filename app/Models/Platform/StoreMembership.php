<?php

namespace App\Models\Platform;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class StoreMembership extends PlatformModel
{
    protected $fillable = ['platform_user_id', 'store_id', 'tenant_user_id', 'role', 'status'];

    protected $casts = ['tenant_user_id' => 'integer'];

    protected $hidden = ['auth_version'];

    protected static function booted(): void
    {
        static::creating(function (self $membership): void {
            $membership->auth_version = (string) Str::uuid();
        });
        static::updating(function (self $membership): void {
            if ($membership->isDirty(['platform_user_id', 'store_id', 'tenant_user_id', 'role', 'status'])) {
                $membership->auth_version = (string) Str::uuid();
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(PlatformUser::class, 'platform_user_id');
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
