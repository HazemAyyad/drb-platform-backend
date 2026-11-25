<?php

namespace App\Console\Commands;

use App\Models\Platform\Store;
use App\Services\Platform\PlatformAudit;
use App\Tenancy\Runtime\IntegrationConnections;
use App\Tenancy\StoreResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PlatformIntegration extends Command
{
    protected $signature = 'platform:integration {action : set|status|disable|app}
        {store : Store UUID, or admin for a unified app} {provider?}
        {--application-id=} {--project-id=} {--platform=android} {--enable} {--force}';

    protected $description = 'Configure isolated providers using JSON on stdin; never put credentials in arguments';

    public function handle(IntegrationConnections $connections): int
    {
        try {
            if (config('platform.mode') !== 'platform') {
                throw new \RuntimeException('platform_required');
            }
            $action = $this->argument('action');
            $storeId = $this->argument('store');
            $admin = $storeId === 'admin';
            if (! $admin) {
                app(StoreResolver::class)->requireStore(Store::findOrFail($storeId));
            }
            $db = DB::connection('platform');
            if ($action === 'status' && ! $admin) {
                $this->line(json_encode($db->table('platform_integration_connections')->where('store_id', $storeId)
                    ->where('environment', config('platform_runtime.environment'))->get(['provider', 'enabled', 'version'])));

                return self::SUCCESS;
            }
            if (! $this->option('force')) {
                throw new \RuntimeException('explicit_force_required');
            }
            if ($action === 'set' && ! $admin) {
                $raw = stream_get_contents(STDIN, 131073);
                $settings = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
                $connections->save($storeId, (string) $this->argument('provider'), $settings, (bool) $this->option('enable'));
            } elseif ($action === 'disable' && ! $admin) {
                $db->table('platform_integration_connections')->where('store_id', $storeId)
                    ->where('environment', config('platform_runtime.environment'))->where('provider', $this->argument('provider'))
                    ->update(['enabled' => false, 'updated_at' => now()]);
            } elseif ($action === 'app') {
                $package = (string) $this->option('application-id');
                $project = (string) $this->option('project-id');
                if (! preg_match('/^[A-Za-z][A-Za-z0-9_]*(?:\.[A-Za-z][A-Za-z0-9_]*){2,}$/D', $package)
                    || ! preg_match('/^[a-z][a-z0-9-]{4,61}[a-z0-9]$/D', $project)
                    || ! in_array($this->option('platform'), ['android', 'ios'], true)) {
                    throw new \RuntimeException('invalid_push_app');
                }
                $key = ['environment' => config('platform_runtime.environment'), 'platform' => $this->option('platform'), 'application_id' => $package];
                $before = $db->table('platform_push_apps')->where($key)->first();
                if ($before && ($before->store_id !== ($admin ? null : $storeId) || $before->firebase_project_id !== $project)) {
                    throw new \RuntimeException('push_app_binding_immutable');
                }
                $db->table('platform_push_apps')->updateOrInsert($key, ['id' => $before?->id ?? (string) Str::uuid(),
                    'store_id' => $admin ? null : $storeId, 'audience' => $admin ? 'admin' : 'customer',
                    'firebase_project_id' => $project, 'enabled' => (bool) $this->option('enable'),
                    'created_at' => $before?->created_at ?? now(), 'updated_at' => now()]);
            } else {
                throw new \RuntimeException('invalid_integration_action');
            }
            if ($action !== 'set') {
                app(PlatformAudit::class)->record('runtime.integration_'.$action,
                    $admin ? null : Store::findOrFail($storeId), null, [
                        'environment' => config('platform_runtime.environment'), 'provider' => $this->argument('provider'),
                        'application_id' => $this->option('application-id'), 'enabled' => (bool) $this->option('enable'),
                    ]);
            }
            $this->line('integration_configuration_saved');

            return self::SUCCESS;
        } catch (\Throwable $error) {
            $this->error(preg_match('/^[a-z_]{1,100}$/D', $error->getMessage()) ? $error->getMessage() : 'integration_configuration_failed');

            return self::FAILURE;
        }
    }
}
