<?php

namespace App\Services\Platform;

use App\Models\Platform\PlatformSession;
use App\Models\Platform\PlatformUser;

final class PlatformApiContext
{
    public ?PlatformUser $user = null;

    public ?PlatformSession $session = null;

    public function clear(): void
    {
        $this->user = null;
        $this->session = null;
    }
}
