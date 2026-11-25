<?php

namespace App\Console\Commands;

use App\Models\Platform\Store;
use App\Services\Platform\PlatformAudit;
use App\Tenancy\Runtime\TaskCatalog;
use App\Tenancy\Runtime\TaskRuns;
use App\Tenancy\StoreResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PlatformRuntime extends Command
{
    protected $signature = 'platform:runtime {action : catalog|enable|disable|dispatch|flush|status|health}
        {store? : Exact store UUID} {--tasks= : Comma-separated reviewed task names}
        {--force : Confirm store configuration change}';

    protected $description = 'Manage explicitly enabled per-store task dispatch, without running legacy cron centrally';

    public function handle(TaskRuns $runs, TaskCatalog $catalog): int
    {
        try {
            $action = $this->argument('action');
            if ($action === 'catalog') {
                $this->line(json_encode($catalog->all()));

                return self::SUCCESS;
            }
            $runs->configured();
            if ($action === 'dispatch') {
                $this->line(json_encode($runs->dispatchDue()));

                return self::SUCCESS;
            }
            $storeId = $this->argument('store');
            if (! Str::isUuid($storeId)) {
                throw new \RuntimeException('exact_store_required');
            }
            app(StoreResolver::class)->requireStore(Store::findOrFail($storeId));
            $db = DB::connection('platform');
            if (in_array($action, ['enable', 'disable'], true)) {
                if (! $this->option('force')) {
                    throw new \RuntimeException('explicit_force_required');
                }
                $tasks = array_values(array_unique(array_filter(explode(',', (string) $this->option('tasks')))));
                foreach ($tasks as $task) {
                    $catalog->get($task);
                }
                $before = $db->table('platform_runtime_stores')->where('store_id', $storeId)->first();
                $db->table('platform_runtime_stores')->updateOrInsert(['store_id' => $storeId], [
                    'enabled' => $action === 'enable', 'tasks' => json_encode($tasks),
                    'created_at' => $before?->created_at ?? now(), 'updated_at' => now(),
                ]);
                app(PlatformAudit::class)->record('runtime.store_configured', Store::findOrFail($storeId),
                    $before ? ['enabled' => (bool) $before->enabled, 'tasks' => json_decode($before->tasks, true)] : null,
                    ['enabled' => $action === 'enable', 'tasks' => $tasks, 'environment' => config('platform_runtime.environment')]);
                $this->line('runtime_store_configuration_saved');
            } elseif ($action === 'health') {
                $run = $runs->create($storeId, 'runtime.health', (string) Str::uuid());
                $runs->enqueue($run);
                $this->line('health_queued:'.$run->id);
            } elseif ($action === 'flush') {
                // Repairs dispatch gaps after a crash. Duplicate queue deliveries
                // are safe because execution is guarded by store/run identity.
                $db->table('platform_task_runs')->where('store_id', $storeId)->where('status', 'queued')
                    ->where('environment', config('platform_runtime.environment'))
                    ->orderBy('id')->limit(100)->get()->each(fn ($run) => $runs->enqueue($run));
                $this->line('queued_dispatches_repaired');
            } elseif ($action === 'status') {
                $this->line(json_encode([
                    'store_id' => $storeId,
                    'states' => $db->table('platform_task_runs')->where('store_id', $storeId)
                        ->where('environment', config('platform_runtime.environment'))->selectRaw('status, COUNT(*) AS count')->groupBy('status')->pluck('count', 'status'),
                    'last_success_at' => $db->table('platform_task_runs')->where('store_id', $storeId)->where('environment', config('platform_runtime.environment'))->where('status', 'succeeded')->max('finished_at'),
                    'stale_running' => $db->table('platform_task_runs')->where('store_id', $storeId)->where('status', 'running')
                        ->where('environment', config('platform_runtime.environment'))
                        ->where('started_at', '<', now()->subMinutes(config('platform_runtime.stale_minutes')))->count(),
                ]));
            } else {
                throw new \RuntimeException('unknown_runtime_action');
            }

            return self::SUCCESS;
        } catch (\Throwable $error) {
            $safe = preg_match('/^[a-z_]{1,100}$/D', $error->getMessage()) ? $error->getMessage() : 'runtime_command_unavailable';
            $this->error($safe);

            return self::FAILURE;
        }
    }
}
