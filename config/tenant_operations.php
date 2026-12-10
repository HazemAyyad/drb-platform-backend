<?php

return [
    'enabled' => (bool) env('TENANT_OPERATIONS_ENABLED', false),
    'provisioner' => env('TENANT_DATABASE_PROVISIONER', 'mysql'),
    'hostinger' => [
        'account' => env('TENANT_HOSTINGER_ACCOUNT', ''),
        'website' => env('TENANT_HOSTINGER_WEBSITE', ''),
        'token_file' => env('TENANT_HOSTINGER_TOKEN_FILE', ''),
    ],
    // A separate infrastructure account. Never used by HTTP or tenant queries.
    'host' => env('TENANT_PROVISIONER_HOST', ''),
    'port' => env('TENANT_PROVISIONER_PORT', 3306),
    'username' => env('TENANT_PROVISIONER_USERNAME', ''),
    'password' => env('TENANT_PROVISIONER_PASSWORD', ''),
    'account_host' => env('TENANT_DATABASE_ACCOUNT_HOST', 'localhost'),
    'mysql_binary' => env('TENANT_MYSQL_BINARY', 'mysql'),
    'dump_binary' => env('TENANT_MYSQLDUMP_BINARY', 'mysqldump'),
    'dump_flavor' => env('TENANT_DUMP_FLAVOR', 'mysql'),
    'files_root' => storage_path('app/tenant-files'),
    'backup_root' => storage_path('app/tenant-backups'),
    // Independent 32-byte base64 key, retained separately from APP_KEY.
    'backup_key' => env('TENANT_BACKUP_KEY', ''),
    'retention_days' => 30,
    'process_timeout' => 1200,
    'max_archive_bytes' => 10 * 1024 * 1024 * 1024,
];
