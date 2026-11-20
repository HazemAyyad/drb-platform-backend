<?php

namespace App\Models\Platform;

class TenantSchemaVersion extends PlatformModel
{
    protected $guarded = [];

    protected $casts = ['migrated_at' => 'immutable_datetime', 'migration_count' => 'integer'];
}
