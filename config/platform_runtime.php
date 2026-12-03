<?php

return [
    // Activation is separate from deployment; never start old cron tasks by accident.
    'enabled' => (bool) env('PLATFORM_RUNTIME_ENABLED', false),
    'environment' => env('PLATFORM_RUNTIME_ENVIRONMENT', 'staging'),
    'queue' => 'tenant-runtime',
    'batch_size' => 100,
    'stale_minutes' => 35,
    'external_delivery_enabled' => (bool) env('PLATFORM_EXTERNAL_DELIVERY_ENABLED', false),
    'shiply_writes_enabled' => (bool) env('PLATFORM_SHIPLY_WRITES_ENABLED', false),
    'meta_writes_enabled' => (bool) env('PLATFORM_META_WRITES_ENABLED', false),
    'realtime_delivery_enabled' => (bool) env('PLATFORM_REALTIME_DELIVERY_ENABLED', false),
];
