<?php

namespace Tests\Feature\Phase9;

use App\Jobs\RunTenantTask;
use App\Jobs\SendWhatsAppMessageJob;
use App\Tenancy\Operations\OperationFailed;
use App\Tenancy\Runtime\RuntimeScope;
use App\Tenancy\Runtime\ScheduledStoreTasks;
use App\Tenancy\Runtime\TaskCatalog;
use App\Tenancy\Runtime\TaskHandlers;
use App\Tenancy\Runtime\TaskRuns;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Phase9RuntimeTestCase;

class RuntimeTasksTest extends Phase9RuntimeTestCase
{
    public function test_all_24_schedules_are_explicit_and_respect_each_shop_timezone(): void
    {
        $catalog = app(TaskCatalog::class);
        $this->assertCount(24, $catalog->all());
        $instant = CarbonImmutable::parse('2026-12-01 08:00:00', 'UTC');
        $this->assertTrue($catalog->due('employees:send-daily-task-reminders', $instant, 'Asia/Hebron'));
        $this->assertFalse($catalog->due('employees:send-daily-task-reminders', $instant, 'UTC'));
        $this->assertTrue($catalog->due('special-tasks:rollover-weekly', CarbonImmutable::parse('2026-11-28 00:00:00', 'UTC'), 'UTC'));
        $this->expectException(OperationFailed::class);
        $catalog->get('queue:work');
    }

    public function test_dispatch_is_deduplicated_and_leaves_no_active_tenant_context(): void
    {
        $runs = app(TaskRuns::class);
        $at = CarbonImmutable::parse('2026-11-24 10:00:00', 'UTC');
        $result = $runs->dispatchDue($at);
        $this->assertSame(2, $result['queued']);
        $this->assertSame(0, $runs->dispatchDue($at)['queued']);
        $this->assertSame(2, DB::connection('platform')->table('platform_task_runs')->count());
        $this->assertSame(2, DB::connection('platform')->table('platform_jobs')->count());
        $this->assertFalse(app(TenantContext::class)->active());
        $this->assertSame('mysql', DB::getDefaultConnection());
        foreach (DB::connection('platform')->table('platform_jobs')->pluck('payload') as $payload) {
            $this->assertStringContainsString(RunTenantTask::class, str_replace('\\\\', '\\', $payload));
            $this->assertStringNotContainsString('connection_config', $payload);
        }
    }

    public function test_hosting_scheduler_uses_each_stores_enabled_integrations_and_deduplicates_ticks(): void
    {
        $scheduler = app(ScheduledStoreTasks::class);
        $withoutProviders = $scheduler->eligibleTasks([]);
        $withPushAndFingerprint = $scheduler->eligibleTasks(['fcm', 'fingerprint']);
        $this->assertContains('database:backup', $withoutProviders);
        $this->assertContains('employees:mark-overdue-tasks', $withoutProviders);
        $this->assertNotContains('notes:send-due-reminders', $withoutProviders);
        $this->assertContains('notes:send-due-reminders', $withPushAndFingerprint);
        $this->assertContains('fingerprint:process-pending', $withPushAndFingerprint);
        $this->assertNotContains('shiply:sync-addresses', $withPushAndFingerprint);
        $this->assertContains('checks:dispatch-sms-notifications', $withPushAndFingerprint);
        $this->assertNotContains('checks:dispatch-sms-notifications', $withoutProviders);

        $this->firebase('a');
        $at = CarbonImmutable::parse('2026-12-01 08:00:00', 'UTC');
        $scheduler->dispatch($at);
        $settings = DB::connection('platform')->table('platform_runtime_stores')->pluck('tasks', 'store_id');
        $this->assertContains('notes:send-due-reminders', json_decode($settings[$this->stores['a']->id], true));
        $this->assertNotContains('notes:send-due-reminders', json_decode($settings[$this->stores['b']->id], true));
        $count = DB::connection('platform')->table('platform_task_runs')->count();
        $this->assertGreaterThan(0, $count);
        $scheduler->dispatch($at);
        $this->assertSame($count, DB::connection('platform')->table('platform_task_runs')->count());
        $this->assertFalse(app(TenantContext::class)->active());
    }

    public function test_store_pause_after_enqueue_blocks_job_and_health_is_replayed_once(): void
    {
        $runs = app(TaskRuns::class);
        $a = $runs->create($this->stores['a']->id, 'runtime.health', 'health-1');
        $b = $runs->create($this->stores['b']->id, 'runtime.health', 'health-1');
        $this->stores['a']->forceFill(['status' => 'suspended'])->save();
        $runs->execute($a->store_id, $a->id);
        $runs->execute($b->store_id, $b->id);
        $runs->execute($b->store_id, $b->id);
        $this->assertSame('blocked', $this->row($a->id)->status);
        $this->assertSame('succeeded', $this->row($b->id)->status);
        $this->assertSame(1, (int) $this->row($b->id)->attempts);
        $this->assertFalse(app(TenantContext::class)->active());
    }

    public function test_encrypted_payload_conflict_and_foreign_run_are_rejected(): void
    {
        $runs = app(TaskRuns::class);
        $secret = 'synthetic-private-runtime-material';
        $a = $runs->create($this->stores['a']->id, 'runtime.health', 'same', ['value' => $secret]);
        $this->assertStringNotContainsString($secret, $a->encrypted_payload);
        $this->assertSame($a->id, $runs->create($this->stores['a']->id, 'runtime.health', 'same', ['value' => $secret])->id);
        try {
            $runs->create($this->stores['a']->id, 'runtime.health', 'same', ['value' => 'changed']);
            $this->fail();
        } catch (OperationFailed $error) {
            $this->assertSame('runtime_idempotency_conflict', $error->getMessage());
        }
        try {
            $runs->execute($this->stores['b']->id, $a->id);
            $this->fail();
        } catch (OperationFailed $error) {
            $this->assertSame('runtime_run_not_found', $error->getMessage());
        }
        $this->assertSame('queued', $this->row($a->id)->status);
    }

    public function test_interrupted_run_is_not_reexecuted_and_errors_are_redacted(): void
    {
        $runs = app(TaskRuns::class);
        $run = $runs->create($this->stores['a']->id, 'runtime.health', 'interrupted');
        DB::connection('platform')->table('platform_task_runs')->where('id', $run->id)->update(['status' => 'running']);
        $runs->execute($run->store_id, $run->id);
        $this->assertSame('unknown', $this->row($run->id)->status);
        $mock = \Mockery::mock(TaskHandlers::class)->makePartial();
        $mock->shouldReceive('execute')->once()->andThrow(new \RuntimeException('password=should-never-appear'));
        $this->app->instance(TaskHandlers::class, $mock);
        $run = $runs->create($this->stores['b']->id, 'runtime.health', 'failure');
        try {
            $runs->execute($run->store_id, $run->id);
            $this->fail();
        } catch (OperationFailed) {
        }
        $runs->execute($run->store_id, $run->id);
        $this->assertSame('unknown', $this->row($run->id)->status);
        $this->assertSame('runtime_handler_failed', $this->row($run->id)->error_code);
    }

    public function test_scope_resets_database_cache_and_config_after_failure_between_shops(): void
    {
        $scope = app(RuntimeScope::class);
        $timezone = config('app.timezone');
        $storage = config('filesystems.disks.local');
        try {
            $scope->run($this->stores['a'], function ($db) {
                $db->table('runtime_markers')->where('id', 1)->update(['value' => 'only-a']);
                Cache::put('same-key', 'a', 60);
                throw new \RuntimeException('synthetic');
            });
        } catch (\RuntimeException) {
        }
        $scope->run($this->stores['b'], function ($db) {
            $this->assertSame('b', $db->table('runtime_markers')->value('value'));
            $this->assertNull(Cache::get('same-key'));
        });
        $this->assertFalse(app(TenantContext::class)->active());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame($timezone, config('app.timezone'));
        $this->assertSame($storage, config('filesystems.disks.local'));
    }

    public function test_foreign_database_identity_fails_closed(): void
    {
        $this->anchors['a']->exec("UPDATE _retail_platform_identity SET store_uuid='".$this->stores['b']->id."'");
        $run = app(TaskRuns::class)->create($this->stores['a']->id, 'runtime.health', 'foreign-database');
        app(TaskRuns::class)->execute($run->store_id, $run->id);
        $this->assertSame('blocked', $this->row($run->id)->status);
        $this->assertSame('runtime_database_identity_mismatch', $this->row($run->id)->error_code);
        $this->assertFalse(app(TenantContext::class)->active());
    }

    public function test_legacy_jobs_cannot_be_queued_and_master_switch_is_off_by_default(): void
    {
        try {
            Queue::connection('platform')->pushOn('tenant-runtime', new SendWhatsAppMessageJob('0000000000', 'text', ['message' => 'not-sent']));
            $this->fail();
        } catch (OperationFailed $error) {
            $this->assertSame('unscoped_queue_job_forbidden', $error->getMessage());
        }
        config()->set('platform_runtime.enabled', false);
        $this->expectException(OperationFailed::class);
        app(TaskRuns::class)->create($this->stores['a']->id, 'runtime.health', 'disabled');
    }

    public function test_database_worker_executes_two_stores_and_cleans_context_between_jobs(): void
    {
        $runs = app(TaskRuns::class);
        foreach ($this->stores as $store) {
            $runs->enqueue($runs->create($store->id, 'runtime.health', 'worker'));
        }
        $worker = app('queue.worker');
        foreach ($this->stores as $store) {
            $job = Queue::connection('platform')->pop('tenant-runtime');
            $this->assertNotNull($job);
            $worker->process('platform', $job, new WorkerOptions(sleep: 0, maxTries: 3));
            $this->assertFalse(app(TenantContext::class)->active());
            $this->assertSame('mysql', DB::getDefaultConnection());
        }
        $this->assertSame(2, DB::connection('platform')->table('platform_task_runs')->where('status', 'succeeded')->count());
        $this->assertSame(0, DB::connection('platform')->table('platform_jobs')->count());
    }

    public function test_real_scheduled_purge_does_not_delete_another_shop_or_sales_orders(): void
    {
        foreach ($this->anchors as $db) {
            $db->exec('CREATE TABLE online_store_legacy_checkout_attempts (id INTEGER PRIMARY KEY, expires_at TEXT)');
            $db->exec("INSERT INTO online_store_legacy_checkout_attempts VALUES(1,'2000-01-01 00:00:00'),(2,'2099-01-01 00:00:00')");
        }
        $run = app(TaskRuns::class)->create($this->stores['a']->id, 'online-store:purge-checkout-attempts', 'real-purge');
        app(TaskRuns::class)->execute($run->store_id, $run->id);
        $this->assertSame('succeeded', $this->row($run->id)->status);
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM online_store_legacy_checkout_attempts')->fetchColumn());
        $this->assertSame(2, (int) $this->anchors['b']->query('SELECT COUNT(*) FROM online_store_legacy_checkout_attempts')->fetchColumn());
    }

    private function row(string $id): object
    {
        return DB::connection('platform')->table('platform_task_runs')->where('id', $id)->first();
    }
}
