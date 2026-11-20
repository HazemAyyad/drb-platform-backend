<?php

namespace App\Models\Platform;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Foundation\Auth\User as Authenticatable;

class PlatformUser extends Authenticatable
{
    use HasUuids;

    protected $connection = 'platform';

    protected $fillable = ['name', 'email', 'phone', 'password', 'status', 'is_super_admin'];

    protected $hidden = ['password', 'remember_token'];

    protected $casts = ['is_super_admin' => 'boolean', 'password' => 'hashed'];

    public function canManagePlatform(): bool
    {
        return $this->status === 'active' && $this->is_super_admin;
    }
}
