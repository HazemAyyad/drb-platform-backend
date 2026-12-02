<?php

namespace App\Tenancy\Runtime;

use App\Jobs\RunTenantTask;
use App\Models\Platform\Store;
use App\Tenancy\Operations\OperationFailed;
use App\Tenancy\Operations\StoreOperationLock;
use App\Tenancy\StoreResolver;
use App\Tenancy\TenantAccessDenied;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class TaskRuns
{
    public function configured(): void
    {
        if (config('platform.mode') !== 'platform' || ! config('platform_runtime.enabled')
            || ! preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/D', (string) config('platform_runtime.environment'))
            || config('queue.connections.platform.driver') !== 'database'
            || config('queue.connections.platform.connection') !== 'platform') {
            throw new OperationFailed('platform_runtime_disabled');
        }
    }

    public function create(string $storeId, string $task, string $dedupe, array $payload = []): object
    {
        $this->configured();
        app(TaskHandlers::class)->assertKnown($task);
        if (! Str::isUuid($storeId) || strlen($dedupe) < 1 || strlen($dedupe) > 200
            || strlen(json_encode($payload, JSON_THROW_ON_ERROR)) > 262144) {
            throw new OperationFailed('invalid_runtime_task');
        }
        $store = Store::findOrFail($storeId);
        app(StoreResolver::class)->requireStore($store);
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        $hash = hash('sha256', $json);
        $key = ['store_id' => $storeId, 'environment' => config('platform_runtime.environment'),
            'task' => $task, 'dedupe_hash' => hash('sha256', $dedupe)];

        return DB::connection('platform')->transaction(function () use ($key, $json, $hash) {
            $db = DB::connection('platform')->table('platform_task_runs');
            // insertOrIgnore handles a concurrent dispatcher on the unique key.
            $db->insertOrIgnore($key + ['id' => (string) Str::uuid(), 'payload_hash' => $hash,
                'encrypted_payload' => Crypt::encryptString($json), 'status' => 'queued', 'attempts' => 0,
                'created_at' => now(), 'updated_at' => now()]);
            $run = (clone $db)->where($key)->lockForUpdate()->first();
            if (! $run || ! hash_equals($run->payload_hash, $hash)) {
                throw new OperationFailed('runtime_idempotency_conflict');
            }

            return $run;
        });
    }

    public function enqueue(object $run): void
    {
        $this->configured();
        $run = DB::connection('platform')->table('platform_task_runs')->where([
            'id' => $run->id, 'store_id' => $run->store_id, 'environment' => config('platform_runtime.environment'),
        ])->first();
        if (! $run) {
            throw new OperationFailed('runtime_run_not_found');
        }
        if ($run->status !== 'queued') {
            return;
        }
        RunTenantTask::dispatch($run->store_id, $run->id)->afterCommit();
        DB::connection('platform')->table('platform_task_runs')->where('id', $run->id)
            ->where('store_id', $run->store_id)->update(['dispatched_at' => now(), 'updated_at' => now()]);
    }

    public function dispatchDue(?CarbonImmutable $at = null): array
    {
        $this->configured();
        if (app(TenantContext::class)->active()) {
            throw new OperationFailed('empty_context_required');
        }
        $at = ($at ?? CarbonImmutable::now('UTC'))->startOfMinute();
        $counts = ['queued' => 0, 'ineligible' => 0, 'failed_stores' => 0];
        DB::connection('platform')->table('platform_runtime_stores')->where('enabled', true)
            ->orderBy('store_id')->chunkById(100, function ($settings) use ($at, &$counts) {
                foreach ($settings as $setting) {
                    $store = Store::find($setting->store_id);
                    try {
                        if (! $store) {
                            throw new OperationFailed('store_unavailable');
                        }
                        app(StoreResolver::class)->requireStore($store);
                    } catch (OperationFailed|TenantAccessDenied $error) {
                        $counts['ineligible']++;

                        continue;
                    }
                    try {
                        foreach (json_decode($setting->tasks, true, flags: JSON_THROW_ON_ERROR) as $task) {
                            if (! app(TaskCatalog::class)->due($task, $at, $store->timezone)) {
                                continue;
                            }
                            $run = $this->create($store->id, $task, 'schedule:'.$at->format('Y-m-d\TH:i:00\Z'));
                            if ($run->status === 'queued' && $run->dispatched_at === null) {
                                $this->enqueue($run);
                                $counts['queued']++;
                            }
                        }
                        $counts['queued'] += app(BusinessPushOutbox::class)->dispatch($store);
                        $counts['queued'] += app(NotificationMailOutbox::class)->dispatch($store);
                        if (config('platform_runtime.external_delivery_enabled') && DB::connection('platform')->table('platform_integration_connections')
                            ->where(['store_id' => $store->id, 'environment' => config('platform_runtime.environment'), 'provider' => 'smtp', 'enabled' => true])->exists()) {
                            $pending = app(StoreOperationLock::class)->run($store->id, fn () => app(RuntimeScope::class)->run($store,
                                fn ($db) => $db->table('online_store_customer_recovery_outbox')->where('store_uuid', $store->id)->where('status', 'pending')
                                    ->orderBy('id')->limit(100)->pluck('id')->all()));
                            foreach ($pending as $outboxId) {
                                $run = $this->create($store->id, 'runtime.recovery-mail', 'recovery:'.$outboxId, ['outbox_id' => $outboxId]);
                                if ($run->status === 'queued' && $run->dispatched_at === null) {
                                    $this->enqueue($run);
                                    $counts['queued']++;
                                }
                            }
                        }
                    } catch (\Throwable) {
                        // A broken tenant or adapter must not stop other shops.
                        // Never log provider payloads, credentials or user data.
                        $counts['failed_stores']++;
                        Log::warning('platform.runtime_dispatch_failed', [
                            'store_id' => $store->id, 'environment' => config('platform_runtime.environment'),
                        ]);
                    }
                }
            }, 'store_id');

        return $counts;
    }

    public function execute(string $storeId, string $runId): void
    {
        $this->configured();
        if (app(TenantContext::class)->active()) {
            throw new OperationFailed('empty_context_required');
        }
        app(StoreOperationLock::class)->run($storeId, function () use ($storeId, $runId) {
            $query = DB::connection('platform')->table('platform_task_runs')->where('id', $runId)->where('store_id', $storeId)
                ->where('environment', config('platform_runtime.environment'));
            $run = (clone $query)->first();
            if (! $run) {
                throw new OperationFailed('runtime_run_not_found');
            }
            if (in_array($run->status, ['succeeded', 'blocked', 'unknown'], true)) {
                return;
            }
            if ($run->status === 'running') {
                // A worker crash can leave an external side effect unacknowledged.
                $query->update(['status' => 'unknown', 'error_code' => 'interrupted_runtime_task', 'finished_at' => now(), 'updated_at' => now()]);

                return;
            }
            $store = Store::findOrFail($storeId);
            try {
                app(StoreResolver::class)->requireStore($store);
                if (array_key_exists($run->task, app(TaskCatalog::class)->all())) {
                    $setting = DB::connection('platform')->table('platform_runtime_stores')->where('store_id', $storeId)->where('enabled', true)->first();
                    if (! $setting || ! in_array($run->task, json_decode($setting->tasks, true), true)) {
                        throw new OperationFailed('runtime_task_disabled');
                    }
                }
                $query->update(['status' => 'running', 'attempts' => $run->attempts + 1, 'started_at' => now(), 'finished_at' => null, 'error_code' => null, 'updated_at' => now()]);
                $payload = json_decode(Crypt::decryptString($run->encrypted_payload), true, flags: JSON_THROW_ON_ERROR);
                if (! hash_equals($run->payload_hash, hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR)))) {
                    throw new OperationFailed('runtime_payload_changed');
                }
                app(TaskHandlers::class)->execute($store, $run, $payload);
                $query->update(['status' => 'succeeded', 'finished_at' => now(), 'updated_at' => now()]);
            } catch (OperationFailed|TenantAccessDenied $error) {
                $code = preg_match('/^[A-Za-z0-9_]{1,100}$/D', $error->getMessage()) ? $error->getMessage() : 'runtime_dependency_unavailable';
                $unknown = in_array($code, ['runtime_command_failed', 'recovery_delivery_unknown', 'mail_delivery_unknown'], true);
                $query->update(['status' => $unknown ? 'unknown' : 'blocked', 'error_code' => $code, 'finished_at' => now(), 'updated_at' => now()]);
            } catch (\Throwable) {
                $query->update(['status' => 'unknown', 'error_code' => 'runtime_handler_failed', 'finished_at' => now(), 'updated_at' => now()]);
                throw new OperationFailed('runtime_handler_failed');
            }
        });
    }
}
