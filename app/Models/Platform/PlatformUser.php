<?php

namespace App\Models\Platform;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Str;

class PlatformUser extends Authenticatable
{
    use HasUuids;

    protected $connection = 'platform';

    protected $fillable = ['name', 'email', 'phone', 'password', 'status', 'is_super_admin'];

    protected $hidden = ['password', 'remember_token', 'auth_version', 'photo_base64'];

    protected $casts = ['is_super_admin' => 'boolean', 'can_write_support' => 'boolean', 'password' => 'hashed'];

    protected static function booted(): void
    {
        static::creating(fn (self $user) => $user->auth_version = (string) Str::uuid());
        static::updating(function (self $user): void {
            if ($user->isDirty(['password', 'status', 'is_super_admin', 'can_write_support'])) {
                $user->auth_version = (string) Str::uuid();
            }
        });
    }

    public function canManagePlatform(): bool
    {
        return $this->status === 'active' && $this->is_super_admin;
    }
}
