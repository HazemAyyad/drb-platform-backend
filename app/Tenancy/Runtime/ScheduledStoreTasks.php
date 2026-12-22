<?php

namespace App\Tenancy\Runtime;

use App\Models\Platform\Store;
use App\Tenancy\StoreResolver;
use Carbon\CarbonImmutable;
use Cron\CronExpression;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Dispatch the reviewed schedules directly from the bounded hosting cron. */
final class ScheduledStoreTasks
{
    private const INITIAL_TASKS = [
        'assets:run-monthly-depreciation', 'employee-tasks:ensure-occurrences',
        'employee-points:run-rules', 'employees:mark-overdue-tasks',
        'database:backup', 'online-store:purge-checkout-attempts',
    ];

    public function __construct(private TaskCatalog $catalog, private TaskRuns $runs) {}

    public function eligibleTasks(array $providers): array
    {
        return array_keys(array_filter($this->catalog->all(), fn (array $spec) =>
            ! array_diff($spec['requires'] ?? [], $providers)
            && (! isset($spec['requires_any']) || array_intersect($spec['requires_any'], $providers))));
    }

    public function dispatch(CarbonImmutable $at): array
    {
        $db = DB::connection('platform');
        $environment = config('platform_runtime.environment');
        $results = [];
        foreach (Store::query()->where('status', 'active')->orderBy('id')->get() as $store) {
            try {
                app(StoreResolver::class)->requireStore($store);
                $providers = $db->table('platform_integration_connections')->where([
                    'store_id' => $store->id, 'environment' => $environment, 'enabled' => true,
                ])->pluck('provider')->all();
                $tasks = $this->eligibleTasks($providers);
                $setting = $db->table('platform_runtime_stores')->where('store_id', $store->id)->first();
                if ($setting && ! $setting->enabled) continue;
                $initial = ! $setting;
                if ($initial || json_decode($setting->tasks, true) !== $tasks) {
                    $db->table('platform_runtime_stores')->updateOrInsert(['store_id' => $store->id], [
                        'enabled' => true, 'tasks' => json_encode($tasks, JSON_THROW_ON_ERROR),
                        'created_at' => $setting?->created_at ?? now(), 'updated_at' => now(),
                    ]);
                }

                foreach ($tasks as $task) {
                    $slot = $this->dueSlot($task, $store, $at, $initial);
                    if ($slot === null) continue;
                    $this->runs->create($store->id, $task, 'schedule:'.$slot->format('Y-m-d\TH:i:00\Z'));
                }
                $results[$store->id] = ['tasks' => count($tasks), 'status' => 'configured'];
            } catch (\Throwable) {
                $results[$store->id] = ['status' => 'deferred'];
                Log::warning('platform.scheduled_store_dispatch_failed', ['store_id' => $store->id]);
            }
        }

        return $results;
    }

    private function dueSlot(string $task, Store $store, CarbonImmutable $at, bool $initial): ?CarbonImmutable
    {
        // The already deployed catch-up scheduler handles special tasks, including missed weeks.
        if ($task === 'special-tasks:rollover-weekly') return null;
        $expression = new CronExpression($this->catalog->get($task)['cron']);
        $slot = CarbonImmutable::instance($expression->getPreviousRunDate($at, 0, true, $store->timezone))->utc();
        if ($initial && in_array($task, self::INITIAL_TASKS, true)) return $slot;

        // Allow the next available hosting tick to recover from a short delay.
        return $slot->greaterThanOrEqualTo($at->subMinutes(2)) ? $slot : null;
    }

    public function executePending(float $deadline, bool $backups = false): array
    {
        $db = DB::connection('platform');
        $tasks = array_keys($this->catalog->all());
        $tasks = $backups ? ['database:backup'] : array_diff($tasks, ['database:backup', 'special-tasks:rollover-weekly']);
        $results = ['states' => [], 'tasks' => []];
        $query = $db->table('platform_task_runs')->where('environment', config('platform_runtime.environment'))
            ->whereIn('task', $tasks)->where('status', 'queued')->orderBy('created_at')->orderBy('id');
        foreach ($query->limit($backups ? 1 : 100)->get() as $run) {
            if (microtime(true) >= $deadline) break;
            try {
                $this->runs->execute($run->store_id, $run->id);
            } catch (\Throwable) {
                // A contended tenant lock leaves this durable run queued for the next tick.
            }
            $state = $db->table('platform_task_runs')->where('id', $run->id)->value('status');
            $results['states'][$state] = ($results['states'][$state] ?? 0) + 1;
            $results['tasks'][$run->task][$state] = ($results['tasks'][$run->task][$state] ?? 0) + 1;
        }

        return $results;
    }
}
