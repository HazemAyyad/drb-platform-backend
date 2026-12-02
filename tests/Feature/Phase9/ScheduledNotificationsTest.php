<?php

namespace Tests\Feature\Phase9;

use App\Models\CronJobLog;
use App\Models\Note;
use App\Models\User;
use App\Support\EmployeePendingTasksForToday;
use App\Support\StoreTimezone;
use App\Tenancy\Operations\OperationFailed;
use App\Tenancy\Operations\TenantExecution;
use App\Tenancy\Runtime\BusinessPushOutbox;
use App\Tenancy\Runtime\PushRegistry;
use App\Tenancy\Runtime\RuntimeScope;
use App\Tenancy\Runtime\ScheduledNotificationCommands;
use App\Tenancy\Runtime\TaskHandlers;
use App\Tenancy\TenantContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\EmployeeWorkspaceSchema;
use Tests\Support\Phase9RuntimeTestCase;

class ScheduledNotificationsTest extends Phase9RuntimeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach ($this->stores as $key => $store) {
            $this->create($key);
            EmployeeWorkspaceSchema::create($this->anchors[$key]);
            app(TenantExecution::class)->run($store, function () {
                (require database_path('migrations/2026_11_29_000003_create_employee_push_outbox_table.php'))->up();
            });
        }
        $this->firebase();
        $this->pushApp();
        $token = $this->login();
        app(PushRegistry::class)->register($this->stores['a']->id, 'customer', '1', hash('sha256', $token), $this->device());
    }

    public function test_reminder_markers_commit_with_outbox_and_are_reused_without_external_delivery(): void
    {
        $previous = Cache::getFacadeRoot();
        Artisan::shouldReceive('call')->twice()->with('notes:send-due-reminders')->andReturnUsing(function () {
            if (! Cache::has('sent-today')) {
                app(BusinessPushOutbox::class)->users('customer', [1], 'Synthetic title', 'Synthetic body');
                Cache::put('sent-today', true, 60);
            }

            return 0;
        });
        $commands = app(ScheduledNotificationCommands::class);
        $commands->execute($this->stores['a'], 'notes:send-due-reminders');
        $commands->execute($this->stores['a'], 'notes:send-due-reminders');
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM employee_push_outbox')->fetchColumn());
        $this->assertSame(1, (int) $this->anchors['a']->query("SELECT COUNT(*) FROM cron_job_logs WHERE command_name='platform.runtime.notification-marker'")->fetchColumn());
        app(TenantExecution::class)->run($this->stores['a'], fn () => $this->assertSame(0, CronJobLog::count()));
        $this->assertSame(0, DB::connection('platform')->table('platform_task_runs')->count());
        $this->assertSame($previous, Cache::getFacadeRoot());
        $this->assertFalse(app(TenantContext::class)->active());
    }

    public function test_a_swallowed_outbox_error_rolls_back_receipts_and_business_writes(): void
    {
        $previous = Cache::getFacadeRoot();
        Artisan::shouldReceive('call')->once()->andReturnUsing(function () {
            DB::table('runtime_markers')->where('id', 1)->update(['value' => 'must-rollback']);
            Cache::put('sent-today', true, 60);
            Schema::drop('employee_push_outbox'); // This is a transaction in guarded SQLite RAM only.
            try {
                app(BusinessPushOutbox::class)->users('customer', [1], 'Title', 'Body');
            } catch (OperationFailed) { /* Original reminder services may catch delivery failures. */
            }

            return 0;
        });
        try {
            app(ScheduledNotificationCommands::class)->execute($this->stores['a'], 'notes:send-due-reminders');
            $this->fail('Caught delivery failure was allowed to commit.');
        } catch (OperationFailed $error) {
            $this->assertSame('runtime_notification_transaction_failed', $error->getMessage());
        }
        $this->assertSame('a', $this->anchors['a']->query('SELECT value FROM runtime_markers WHERE id=1')->fetchColumn());
        $this->assertSame(0, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM cron_job_logs')->fetchColumn());
        $this->assertSame(0, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM employee_push_outbox')->fetchColumn());
        $this->assertSame($previous, Cache::getFacadeRoot());
        $this->assertFalse(app(TenantContext::class)->active());
    }

    public function test_receipts_with_the_same_key_are_independent_between_shops_and_expire(): void
    {
        $previous = Cache::getFacadeRoot();
        $values = [];
        Artisan::shouldReceive('call')->times(3)->andReturnUsing(function () use (&$values) {
            $store = app(TenantContext::class)->store()->id;
            $values[] = Cache::get('same-marker');
            Cache::put('same-marker', $store, 60);

            return 0;
        });
        $commands = app(ScheduledNotificationCommands::class);
        $commands->execute($this->stores['a'], 'notes:send-due-reminders');
        $commands->execute($this->stores['b'], 'notes:send-due-reminders');
        $this->travel(61)->seconds();
        $commands->execute($this->stores['a'], 'notes:send-due-reminders');
        $this->assertSame([null, null, null], $values);
        $this->assertSame($previous, Cache::getFacadeRoot());
        foreach (['a', 'b'] as $key) {
            $this->assertSame(1, (int) $this->anchors[$key]->query('SELECT COUNT(*) FROM cron_job_logs')->fetchColumn());
        }
    }

    public function test_reviewed_notification_commands_reach_the_boundary_without_legacy_provider_polling(): void
    {
        Artisan::shouldReceive('call')->times(11)->andReturn(0);
        foreach (ScheduledNotificationCommands::TASKS as $task) {
            app(TaskHandlers::class)->execute($this->stores['a'], (object) ['task' => $task], []);
        }
        foreach (['shiply:sync-addresses', 'fingerprint:process-pending', 'whatsapp:send-no-reply-reminders'] as $task) {
            $this->assertFalse(ScheduledNotificationCommands::handles($task));
        }
        $this->assertFalse(app(TenantContext::class)->active());
    }

    public function test_actual_low_stock_command_notifies_its_shop_once_without_changing_inventory(): void
    {
        foreach ($this->stores as $store) {
            app(TenantExecution::class)->run($store, function () {
                User::forceCreate(['id' => 10, 'name' => 'Synthetic manager', 'email' => 'manager@example.test', 'type' => 'admin', 'password' => 'unused', 'is_blocked' => false]);
                DB::table('online_store_listings')->update(['status' => 'published', 'online_stock_limit' => 0]);
            });
        }
        $command = app(ScheduledNotificationCommands::class);
        $command->execute($this->stores['a'], 'online-store:notify-low-stock');
        $count = (int) $this->anchors['a']->query("SELECT COUNT(*) FROM admin_notifications WHERE type='online_store_low_stock'")->fetchColumn();
        $this->assertGreaterThan(0, $count);
        $command->execute($this->stores['a'], 'online-store:notify-low-stock');
        $this->assertSame($count, (int) $this->anchors['a']->query("SELECT COUNT(*) FROM admin_notifications WHERE type='online_store_low_stock'")->fetchColumn());
        $this->assertSame(0, (int) $this->anchors['b']->query('SELECT COUNT(*) FROM admin_notifications')->fetchColumn());
        $this->assertFalse(app(TenantContext::class)->active());
    }

    public function test_the_actual_note_command_preserves_the_inbox_and_due_cursor_between_shops(): void
    {
        foreach ($this->stores as $store) {
            app(TenantExecution::class)->run($store, function () {
                User::forceCreate(['id' => 10, 'name' => 'Synthetic owner', 'email' => 'synthetic@example.test',
                    'password' => 'synthetic-only', 'type' => 'admin', 'is_blocked' => false]);
                Note::create(['id' => 1, 'owner_user_id' => 10, 'title' => 'Private synthetic reminder',
                    'is_archived' => false, 'reminder_at' => now()->subMinute()]);
            });
        }
        app(ScheduledNotificationCommands::class)->execute($this->stores['a'], 'notes:send-due-reminders');
        $this->assertNotNull($this->anchors['a']->query('SELECT reminder_notified_at FROM notes WHERE id=1')->fetchColumn());
        $this->assertNull($this->anchors['b']->query('SELECT reminder_notified_at FROM notes WHERE id=1')->fetchColumn());
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM admin_notifications')->fetchColumn());
        $this->assertSame(0, (int) $this->anchors['b']->query('SELECT COUNT(*) FROM admin_notifications')->fetchColumn());
        app(ScheduledNotificationCommands::class)->execute($this->stores['a'], 'notes:send-due-reminders');
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM admin_notifications')->fetchColumn());
    }

    public function test_original_cron_logs_remain_visible_and_finish_normally(): void
    {
        app(ScheduledNotificationCommands::class)->execute($this->stores['a'], 'employees:send-hourly-reminders');
        app(TenantExecution::class)->run($this->stores['a'], function () {
            $row = CronJobLog::firstOrFail();
            $this->assertSame('employees:send-hourly-reminders', $row->command_name);
            $this->assertSame('success', $row->status);
            $this->assertNotNull($row->finished_at);
        });
    }

    public function test_hourly_reminders_use_the_selected_shops_calendar_at_a_timezone_boundary(): void
    {
        $this->travelTo(Carbon::parse('2026-12-01 00:00:00', 'UTC'));
        $this->stores['a']->forceFill(['timezone' => 'America/New_York'])->save();
        $this->stores['b']->forceFill(['timezone' => 'Pacific/Auckland'])->save();
        app(RuntimeScope::class)->run($this->stores['a'], function () {
            User::forceCreate(['id' => 20, 'name' => 'Synthetic employee', 'email' => 'clock@example.test',
                'password' => 'synthetic-only', 'type' => 'employee', 'is_blocked' => false]);
            DB::table('employee_details')->insert(['id' => 1, 'user_id' => 20, 'is_suspended' => false,
                'weekly_days_off' => '[]', 'fingerprint_enabled' => true, 'start_work_time' => '08:00:00', 'end_work_time' => '23:59:00']);
            DB::table('employee_tasks')->insert(['id' => 1, 'employee_id' => 1, 'name' => 'Synthetic local task',
                'status' => 'pending', 'is_canceled' => false, 'is_paused' => false,
                'start_time' => '2026-11-30 09:00:00', 'end_time' => '2026-11-30 23:59:00', 'not_shown_for_employee' => false]);
            $this->assertSame('2026-11-30', EmployeePendingTasksForToday::todayDateString());
        });
        app(ScheduledNotificationCommands::class)->execute($this->stores['a'], 'employees:send-hourly-reminders');
        $rows = $this->anchors['a']->query('SELECT data FROM employee_notifications')->fetchAll(\PDO::FETCH_COLUMN);
        $this->assertCount(1, $rows);
        $this->assertSame('2026-11-30', json_decode($rows[0], true)['date']);
        app(RuntimeScope::class)->run($this->stores['b'], fn () => $this->assertSame('2026-12-01', EmployeePendingTasksForToday::todayDateString()));
        $this->assertSame('Asia/Hebron', StoreTimezone::name());
        $this->assertFalse(app(TenantContext::class)->active());
    }
}
