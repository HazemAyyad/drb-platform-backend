<?php

namespace App\Policies\Platform;

use App\Models\Platform\PlatformUser;

class PlatformResourcePolicy
{
    public function before(PlatformUser $user): ?bool
    {
        return $user->canManagePlatform() ? true : false;
    }

    public function viewAny(PlatformUser $user): bool
    {
        return false;
    }

    public function create(PlatformUser $user): bool
    {
        return false;
    }

    public function update(PlatformUser $user, object $model): bool
    {
        return false;
    }

    public function delete(PlatformUser $user, object $model): bool
    {
        return false;
    }
}
