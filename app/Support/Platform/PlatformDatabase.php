<?php

namespace App\Support\Platform;

final class PlatformDatabase
{
    public static function assertConfigured(): void
    {
        $central = (string) config('database.connections.platform.database', '');
        $default = (string) config('database.default');
        $tenant = (string) config("database.connections.{$default}.database", '');
        abort_if($central === '' || $default === 'platform' || $central === $tenant, 503,
            'Configure a separate platform database before using the platform.');
        abort_unless(in_array(config('database.connections.platform.driver'), ['mysql', 'sqlite'], true), 503);
    }
}
