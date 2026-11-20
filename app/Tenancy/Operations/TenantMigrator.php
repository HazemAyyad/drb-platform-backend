<?php

namespace App\Tenancy\Operations;

use App\Models\Platform\TenantSchemaVersion;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

class TenantMigrator
{
    public function migrate(): array
    {
        $context = app(TenantContext::class);
        if (Artisan::call('migrate', ['--database' => $context->connectionName(),
            '--path' => 'database/migrations', '--force' => true]) !== 0) {
            throw new OperationFailed('tenant_migration_failed');
        }
        $files = glob(database_path('migrations/*.php'));
        sort($files);
        $hash = hash_init('sha256');
        $names = [];
        foreach ($files as $file) {
            $name = pathinfo($file, PATHINFO_FILENAME);
            $names[] = $name;
            hash_update($hash, $name."\0".hash_file('sha256', $file)."\n");
        }
        $ran = DB::table('migrations')->pluck('migration')->all();
        if (array_diff($names, $ran) !== []) {
            throw new OperationFailed('tenant_migrations_incomplete');
        }
        $data = ['source_sha256' => hash_final($hash), 'migration_count' => count($ran), 'migrated_at' => now()];
        TenantSchemaVersion::updateOrCreate(['store_id' => $context->store()->id], $data);

        return array_diff_key($data, ['migrated_at' => true]);
    }
}
