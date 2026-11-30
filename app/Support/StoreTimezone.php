<?php

namespace App\Support;

use App\Tenancy\TenantContext;

final class StoreTimezone
{
    public static function name(string $legacy = 'Asia/Hebron'): string
    {
        if (config('platform.mode') === 'platform') {
            $context = app(TenantContext::class);
            if ($context->active()) {
                return $context->store()->timezone;
            }
        }

        return $legacy;
    }
}
