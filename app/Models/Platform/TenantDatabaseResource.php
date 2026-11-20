<?php

namespace App\Models\Platform;

class TenantDatabaseResource extends PlatformModel
{
    protected $guarded = [];

    protected $hidden = ['connection_config', 'database_name'];

    protected $casts = ['connection_config' => 'encrypted:array', 'database_created' => 'boolean'];
}
