<?php

namespace Tests\Feature\Phase9;

use App\Models\EmployeeDetail;
use App\Models\NotificationPolicy;
use App\Models\Platform\PlatformUser;
use App\Models\Platform\StoreMembership;
use App\Models\SupportConversation;
use App\Models\SupportMessage;
use App\Models\User;
use App\Services\AdminNotificationService;
use App\Services\EmployeeNotificationService;
use App\Services\Support\SupportMessageManager;
use App\Tenancy\Operations\TenantExecution;
use App\Tenancy\Runtime\BusinessPushOutbox;
use App\Tenancy\Runtime\ExternalDelivery;
use App\Tenancy\Runtime\IntegrationConnections;
use App\Tenancy\Runtime\PushRegistry;
use App\Tenancy\Runtime\TaskRuns;
use App\Tenancy\StoreTokenIssuer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EmployeeWorkspaceSchema;
use Tests\Support\Phase9RuntimeTestCase;

class BusinessPushOutboxTest extends Phase9RuntimeTestCase
{
    private string $employeeToken;

    private PlatformUser $staff;

    private string $customerToken;

    private array $adminDevice;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ($this->stores as $key => $store) {
            $this->create($key);
            EmployeeWorkspaceSchema::create($this->anchors[$key]);
            app(TenantExecution::class)->run($store, function () {
                (require database_path('migrations/2026_11_29_000003_create_employee_push_outbox_table.php'))->up();
                (require database_path('migrations/2026_11_29_000002_create_employee_operation_requests_table.php'))->up();
                User::forceCreate(['id' => 10, 'name' => 'Owner', 'email' => 'owner@synthetic.test', 'password' => 'unused', 'type' => 'admin', 'is_blocked' => false]);
                User::forceCreate(['id' => 20, 'name' => 'Employee', 'email' => 'staff@synthetic.test', 'password' => 'unused', 'type' => 'employee', 'is_blocked' => false]);
                DB::table('employee_details')->insert(['id' => 1, 'user_id' => 20, 'is_suspended' => false]);
                DB::table('users')->where('id', 20)->update(['fcm_token' => 'original-token-never-send']);
                DB::table('admin_device_tokens')->insert(['user_id' => 10, 'fcm_token' => 'original-admin-token-never-send']);
            });
            $this->memberships[$key]->update(['tenant_user_id' => 10]);
            $this->tokens[$key] = app(StoreTokenIssuer::class)->issue($this->owner, $this->memberships[$key]);
        }
        $this->firebase();
        app(IntegrationConnections::class)->save($this->stores['b']->id, 'fcm', app(IntegrationConnections::class)->require($this->stores['a']->id, 'fcm'), true);
        $this->pushApp('a', 'admin');
        $this->pushApp('a');
        $this->adminDevice = $this->device('a', ['application_id' => 'com.example.admin']);
        app(PushRegistry::class)->register($this->stores['a']->id, 'admin', $this->owner->id, substr($this->tokens['a'], 4, 36), $this->adminDevice);
        app(PushRegistry::class)->register($this->stores['b']->id, 'admin', $this->owner->id, substr($this->tokens['b'], 4, 36), $this->device('b', ['application_id' => 'com.example.admin']));
        $this->staff = PlatformUser::create(['name' => 'Employee', 'email' => 'employee@synthetic.test', 'password' => 'unused', 'status' => 'active']);
        $member = StoreMembership::create(['store_id' => $this->stores['a']->id, 'platform_user_id' => $this->staff->id,
            'tenant_user_id' => 20, 'role' => 'employee', 'status' => 'active']);
        $this->employeeToken = app(StoreTokenIssuer::class)->issue($this->staff, $member);
        app(PushRegistry::class)->register($this->stores['a']->id, 'admin', $this->staff->id, substr($this->employeeToken, 4, 36), $this->device('a', ['application_id' => 'com.example.admin']));
        $this->customerToken = $this->login();
        app(PushRegistry::class)->register($this->stores['a']->id, 'customer', '1', hash('sha256', $this->customerToken), $this->device());
    }

    private function countRows(string $table, string $store = 'a'): int
    {
        return (int) $this->anchors[$store]->query('SELECT COUNT(*) FROM '.$table)->fetchColumn();
    }

    public function test_notification_presentation_uses_the_selected_policy_without_legacy_tokens_or_sound_urls(): void
    {
        app(TenantExecution::class)->run($this->stores['a'], function () {
            app(\App\Services\NotificationControlService::class)->syncDefaults();
            $policy = NotificationPolicy::where('notification_type', 'employee_loan_request')->firstOrFail();
            $policy->update(['is_enabled' => true, 'push_enabled' => true, 'in_app_enabled' => true, 'vibration_enabled' => false, 'priority' => 'low', 'show_on_lock_screen' => false]);
            app(AdminNotificationService::class)->create('employee_loan_request', 'Synthetic policy', 'Synthetic local body');
        });
        $payload = app(TenantExecution::class)->run($this->stores['a'], fn () => json_decode(Crypt::decryptString(DB::table('employee_push_outbox')->value('encrypted_payload')), true));
        $this->assertSame('low', $payload['presentation']['notification_priority']);
        $this->assertSame('0', $payload['presentation']['notification_vibration']);
        $this->assertSame('0', $payload['presentation']['notification_lock_screen']);
        $this->assertStringEndsWith('_no_vibration', $payload['presentation']['notification_channel_id']);
        $this->assertArrayNotHasKey('notification_requested_sound_url', $payload['presentation']);
        $this->assertStringNotContainsString('original-admin-token', json_encode($payload));
        $this->assertSame(0, $this->countRows('employee_push_outbox', 'b'));
    }

    public function test_manual_notification_reports_queued_delivery_and_replay_does_not_duplicate_the_inbox(): void
    {
        $sound = app(TenantExecution::class)->run($this->stores['a'], function () {
            app(\App\Services\NotificationControlService::class)->syncDefaults();
            return \App\Models\NotificationSound::where('key', 'default')->firstOrFail()->id;
        });
        $values = ['audience' => 'selected', 'employee_ids' => [1], 'title' => 'Synthetic announcement', 'body' => 'Synthetic body',
            'sound_id' => $sound, 'priority' => 'normal', 'vibration_enabled' => true, 'push_enabled' => true];
        $headers = ['Authorization' => 'Bearer '.$this->tokens['a'], 'X-Store-ID' => $this->stores['a']->id, 'X-Operation-ID' => (string) Str::uuid()];
        for ($i = 0; $i < 2; $i++) {
            $this->flushHeaders();
            $this->postJson('/api/admin/notifications/manual-employees', $values, $headers)->assertCreated()
                ->assertJsonPath('summary.push_sent', 0)->assertJsonPath('summary.push_queued', 1);
        }
        $this->assertSame(1, $this->countRows('employee_notifications'));
        $this->assertSame(1, $this->countRows('employee_push_outbox'));
        $this->assertSame(0, $this->countRows('employee_notifications', 'b'));
    }

    public function test_uploaded_sound_uses_only_the_current_registered_device_ready_channel(): void
    {
        $channel = 'dr_bike_custom_'.str_repeat('a', 20).'_900_v1';
        app(TenantExecution::class)->run($this->stores['a'], function () use ($channel) {
            app(\App\Services\NotificationControlService::class)->syncDefaults();
            $sound = \App\Models\NotificationSound::forceCreate(['id' => 900, 'key' => 'custom_synthetic', 'name' => 'Synthetic custom',
                'source' => 'uploaded', 'version' => 1, 'is_active' => true, 'file_path' => 'NotificationSounds/synthetic.wav']);
            NotificationPolicy::where('notification_type', 'employee_loan_request')->update(['sound_id' => $sound->id]);
            $device = \App\Models\AdminDeviceToken::create(['user_id' => 10, 'fcm_token' => $this->adminDevice['token']]);
            \App\Models\NotificationDeviceSound::create(['admin_device_token_id' => $device->id, 'notification_sound_id' => $sound->id,
                'sound_version' => 1, 'status' => 'ready', 'channel_id' => $channel]);
            $row = DB::connection('platform')->table('platform_push_devices')->where('token_hash', hash('sha256', $this->adminDevice['token']))->first();
            $presentation = app(\App\Tenancy\Runtime\PushPresentation::class)->forDevice($row, 'employee_loan_request', []);
            $this->assertSame($channel.'_no_vibration', $presentation['notification_channel_id']);
            $this->assertArrayNotHasKey('notification_sound_url', $presentation);
            \App\Models\NotificationDeviceSound::query()->update(['status' => 'failed']);
            $fallback = app(\App\Tenancy\Runtime\PushPresentation::class)->forDevice($row, 'employee_loan_request', []);
            $this->assertNotSame($channel, $fallback['notification_channel_id'] ?? null);
        });
    }

    public function test_device_cannot_mark_another_shop_sound_channel_ready(): void
    {
        app(TenantExecution::class)->run($this->stores['a'], fn () => \App\Models\NotificationSound::forceCreate([
            'id' => 900, 'key' => 'custom_report', 'name' => 'Synthetic report', 'source' => 'uploaded', 'version' => 1, 'is_active' => true,
        ]));
        $environment = substr(hash('sha256', rtrim(config('app.url'), '/').'/'), 0, 20);
        $scope = substr(hash('sha256', $environment.'|'.$this->stores['a']->id.'|'.$this->owner->id), 0, 20);
        $values = ['fcm_token' => $this->adminDevice['token'], 'sounds' => [['sound_id' => 900, 'version' => 1, 'status' => 'ready', 'channel_id' => 'dr_bike_custom_'.str_repeat('b', 20).'_900_v1']]];
        $headers = ['Authorization' => 'Bearer '.$this->tokens['a'], 'X-Store-ID' => $this->stores['a']->id, 'X-Operation-ID' => (string) Str::uuid()];
        $this->flushHeaders();
        $this->postJson('/api/admin/notification-device-sounds/sync', $values, $headers)->assertUnprocessable();
        $this->assertSame(0, $this->countRows('notification_device_sounds'));
        $values['sounds'][0]['channel_id'] = 'dr_bike_custom_'.$scope.'_900_v1';
        $headers['X-Operation-ID'] = (string) Str::uuid();
        $this->flushHeaders();
        $this->postJson('/api/admin/notification-device-sounds/sync', $values, $headers)->assertOk()->assertJsonPath('status', 'success');
        $this->assertSame(1, $this->countRows('notification_device_sounds'));
        $this->assertSame(0, $this->countRows('notification_device_sounds', 'b'));
    }

    public function test_business_rollback_has_no_central_job_and_committed_push_is_encrypted_and_dispatched_once(): void
    {
        try {
            app(TenantExecution::class)->run($this->stores['a'], fn () => DB::transaction(function () {
                app(AdminNotificationService::class)->create('employee_loan_request', 'Synthetic title', 'Private body');
                throw new \RuntimeException('rollback');
            }));
        } catch (\RuntimeException $e) {
            $this->assertSame('rollback', $e->getMessage());
        }
        $this->assertSame(0, $this->countRows('employee_push_outbox'));
        $this->assertSame(0, $this->countRows('admin_notifications'));
        $this->assertSame(0, DB::connection('platform')->table('platform_jobs')->count());
        app(TenantExecution::class)->run($this->stores['a'], fn () => DB::transaction(fn () => app(AdminNotificationService::class)->create('employee_loan_request', 'Synthetic title', 'Private body')));
        $this->assertSame(1, $this->countRows('employee_push_outbox'));
        $this->assertSame(0, $this->countRows('employee_push_outbox', 'b'));
        $this->assertStringNotContainsString('Private body', $this->anchors['a']->query('SELECT encrypted_payload FROM employee_push_outbox')->fetchColumn());
        $this->assertSame(0, DB::connection('platform')->table('platform_task_runs')->count());
        $this->assertSame(1, app(BusinessPushOutbox::class)->dispatch($this->stores['a']));
        $this->assertSame(0, app(BusinessPushOutbox::class)->dispatch($this->stores['a']));
        $transport = \Mockery::mock(ExternalDelivery::class);
        $transport->shouldReceive('push')->once()->withArgs(function ($settings, $token, $payload) {
            $this->assertSame($this->adminDevice['token'], $token);
            $this->assertSame($this->owner->id, $payload['actor_id']);
            $this->assertSame($this->stores['a']->id, $payload['store_id']);
            $this->assertSame('employee_loan_request', $payload['type']);

            return true;
        });
        $this->app->instance(ExternalDelivery::class, $transport);
        $run = DB::connection('platform')->table('platform_task_runs')->first();
        app(TaskRuns::class)->execute($run->store_id, $run->id);
        app(TaskRuns::class)->execute($run->store_id, $run->id);
        $this->assertSame('succeeded', DB::connection('platform')->table('platform_task_runs')->value('status'));
    }

    public function test_suspended_employee_cannot_receive_a_committed_queued_business_notification(): void
    {
        app(TenantExecution::class)->run($this->stores['a'], function () {
            app(EmployeeNotificationService::class)->create(EmployeeDetail::findOrFail(1), 'salary_paid', 'Salary', 'Synthetic only');
        });
        $this->assertSame(1, $this->countRows('employee_push_outbox'));
        $this->anchors['a']->exec('UPDATE employee_details SET is_suspended=1 WHERE id=1');
        app(BusinessPushOutbox::class)->dispatch($this->stores['a']);
        $transport = \Mockery::mock(ExternalDelivery::class);
        $transport->shouldNotReceive('push');
        $this->app->instance(ExternalDelivery::class, $transport);
        $run = DB::connection('platform')->table('platform_task_runs')->first();
        app(TaskRuns::class)->execute($run->store_id, $run->id);
        $this->assertSame('push_actor_unavailable', DB::connection('platform')->table('platform_task_runs')->value('error_code'));
    }

    public function test_failed_employee_request_ledger_rolls_back_its_notification_outbox_too(): void
    {
        $this->anchors['a']->exec("CREATE TRIGGER reject_business BEFORE INSERT ON employee_operation_requests BEGIN SELECT RAISE(ABORT, 'rollback'); END");
        $this->postJson('/api/employee/add/loan/order', ['loan_value' => 100], ['Authorization' => 'Bearer '.$this->employeeToken,
            'X-Operation-ID' => (string) Str::uuid()])->assertStatus(500);
        $this->assertSame(0, $this->countRows('employee_orders'));
        $this->assertSame(0, $this->countRows('employee_push_outbox'));
        $this->assertSame(0, DB::connection('platform')->table('platform_task_runs')->count());
    }

    public function test_rotation_between_commit_and_dispatch_cannot_receive_the_old_snapshot(): void
    {
        app(TenantExecution::class)->run($this->stores['a'], fn () => app(AdminNotificationService::class)->create('employee_loan_request', 'Title', 'Body'));
        $this->adminDevice['token'] .= '-rotated';
        app(PushRegistry::class)->register($this->stores['a']->id, 'admin', $this->owner->id, substr($this->tokens['a'], 4, 36), $this->adminDevice);
        app(BusinessPushOutbox::class)->dispatch($this->stores['a']);
        $transport = \Mockery::mock(ExternalDelivery::class);
        $transport->shouldNotReceive('push');
        $this->app->instance(ExternalDelivery::class, $transport);
        $run = DB::connection('platform')->table('platform_task_runs')->first();
        app(TaskRuns::class)->execute($run->store_id, $run->id);
        $this->assertSame('push_actor_or_token_changed', DB::connection('platform')->table('platform_task_runs')->value('error_code'));
    }

    public function test_scheduler_drains_committed_outbox_and_expires_stale_events_without_duplicates(): void
    {
        app(TenantExecution::class)->run($this->stores['a'], function () {
            app(AdminNotificationService::class)->create('employee_loan_request', 'Title', 'Body');
            app(EmployeeNotificationService::class)->create(EmployeeDetail::findOrFail(1), 'salary_paid', 'Salary', 'Old');
        });
        // Expire every old event, then add one fresh operation.
        $this->anchors['a']->exec("UPDATE employee_push_outbox SET expires_at='2000-01-01 00:00:00'");
        app(TenantExecution::class)->run($this->stores['a'], fn () => app(AdminNotificationService::class)->create('employee_loan_request', 'Fresh', 'Body'));
        $runs = app(TaskRuns::class);
        $at = CarbonImmutable::parse('2026-11-24 10:00:00', 'UTC');
        $this->assertSame(3, $runs->dispatchDue($at)['queued']); // two catalog ticks + one push
        $this->assertSame(0, $runs->dispatchDue($at)['queued']);
        $this->assertSame(1, DB::connection('platform')->table('platform_task_runs')->where('task', 'runtime.push')->count());
    }

    public function test_chat_push_targets_its_authorized_shop_and_customer_and_does_not_repeat_replayed_messages(): void
    {
        app(TenantExecution::class)->run($this->stores['a'], function () {
            DB::transaction(function () {
                $thread = SupportConversation::create(['source' => 'online_store', 'requester_user_id' => 1, 'created_by_user_id' => 1,
                    'subject' => 'Private chat', 'status' => 'open', 'context_type' => 'general', 'support_unread_count' => 0, 'requester_unread_count' => 0]);
                $id = (string) Str::uuid();
                $manager = app(SupportMessageManager::class);
                $manager->create($thread, User::findOrFail(1), SupportMessage::SENDER_STORE_CUSTOMER, 'Private text', [], $id, platformCustomerText: true);
                $manager->create($thread, User::findOrFail(1), SupportMessage::SENDER_STORE_CUSTOMER, 'Private text', [], $id, platformCustomerText: true);
                $manager->create($thread, User::findOrFail(10), SupportMessage::SENDER_SUPPORT, 'Private reply', [], (string) Str::uuid(), platformSupportText: true);
            });
        });
        $this->assertSame(2, $this->countRows('employee_push_outbox'));
        $this->assertSame(0, $this->countRows('employee_push_outbox', 'b'));
        $this->assertSame(2, app(BusinessPushOutbox::class)->dispatch($this->stores['a']));
        $transport = \Mockery::mock(ExternalDelivery::class);
        $transport->shouldReceive('push')->twice()->withArgs(function ($settings, $token, $payload) {
            $this->assertContains($payload['actor_kind'], ['customer', 'admin']);
            $this->assertSame($this->stores['a']->id, $payload['store_id']);
            $this->assertStringNotContainsString('Private text', $payload['body']);

            return true;
        });
        $this->app->instance(ExternalDelivery::class, $transport);
        foreach (DB::connection('platform')->table('platform_task_runs')->get() as $run) {
            app(TaskRuns::class)->execute($run->store_id, $run->id);
        }
        $this->assertSame(2, DB::connection('platform')->table('platform_task_runs')->where('status', 'succeeded')->count());
    }

    public function test_admin_inbox_keeps_shop_and_role_boundaries_and_read_receipts(): void
    {
        app(TenantExecution::class)->run($this->stores['a'], fn () => app(AdminNotificationService::class)->create('employee_loan_request', 'Title', 'Body'));
        $headers = ['Authorization' => 'Bearer '.$this->tokens['a']];
        $this->getJson('/api/admin/notifications', $headers)->assertJsonPath('status', 'success')->assertJsonCount(1, 'notifications.data');
        $this->getJson('/api/admin/notifications', ['Authorization' => 'Bearer '.$this->tokens['b']])->assertJsonCount(0, 'notifications.data');
        $this->getJson('/api/admin/notifications', ['Authorization' => 'Bearer '.$this->employeeToken])->assertForbidden();
        $read = $headers + ['X-Operation-ID' => (string) Str::uuid()];
        $this->postJson('/api/admin/notifications/1/read', [], $read)->assertJsonPath('status', 'success');
        $this->postJson('/api/admin/notifications/1/read', [], $read)->assertJsonPath('status', 'success');
        $this->assertSame(1, $this->countRows('admin_notification_receipts'));
    }

    public function test_lock_screen_privacy_policy_keeps_sensitive_text_only_in_the_inbox(): void
    {
        app(TenantExecution::class)->run($this->stores['a'], function () {
            NotificationPolicy::create(['notification_type' => 'employee_loan_request', 'is_enabled' => true,
                'in_app_enabled' => true, 'push_enabled' => true, 'show_on_lock_screen' => false, 'audience' => 'all_admins']);
            app(AdminNotificationService::class)->create('employee_loan_request', 'Sensitive title', 'Sensitive body');
        });
        $this->assertSame(1, $this->countRows('employee_push_outbox'));
        $payload = json_decode(Crypt::decryptString($this->anchors['a']->query('SELECT encrypted_payload FROM employee_push_outbox')->fetchColumn()), true);
        $this->assertNotSame('Sensitive title', $payload['title']);
        $this->assertNotSame('Sensitive body', $payload['body']);
        $this->assertSame('Sensitive body', $this->anchors['a']->query('SELECT body FROM admin_notifications')->fetchColumn());
    }

    public function test_pending_credential_sync_blocks_employee_push_until_the_identity_is_consistent(): void
    {
        app(TenantExecution::class)->run($this->stores['a'], fn () => app(EmployeeNotificationService::class)->create(EmployeeDetail::findOrFail(1), 'salary_paid', 'Salary', 'Synthetic'));
        app(BusinessPushOutbox::class)->dispatch($this->stores['a']);
        app(TenantExecution::class)->run($this->stores['a'], function () {
            (require database_path('migrations/2026_11_29_000004_create_employee_identity_outbox_table.php'))->up();
            DB::table('employee_identity_outbox')->insert(['id' => (string) Str::uuid(), 'tenant_user_id' => 20,
                'encrypted_plan' => Crypt::encryptString('{}'), 'created_at' => now()]);
        });
        $transport = \Mockery::mock(ExternalDelivery::class);
        $transport->shouldNotReceive('push');
        $this->app->instance(ExternalDelivery::class, $transport);
        $run = DB::connection('platform')->table('platform_task_runs')->first();
        app(TaskRuns::class)->execute($run->store_id, $run->id);
        $this->assertSame('push_identity_sync_pending', DB::connection('platform')->table('platform_task_runs')->value('error_code'));
    }

    private function dueReminderRun(string $dedupe): object
    {
        $store = $this->stores['a'];
        $task = 'employees:dispatch-operational-reminders';
        DB::connection('platform')->table('platform_runtime_stores')->updateOrInsert(['store_id' => $store->id],
            ['enabled' => true, 'tasks' => json_encode([$task]), 'created_at' => now(), 'updated_at' => now()]);

        return app(TaskRuns::class)->create($store->id, $task, $dedupe);
    }

    private function seedDueReminder(): void
    {
        foreach ($this->stores as $store) {
            app(TenantExecution::class)->run($store, function () {
                DB::table('employee_reminders')->insert(['id' => 1, 'employee_id' => 1, 'title' => 'Synthetic reminder',
                    'scheduled_at' => now()->subMinute(), 'repeat_type' => 'once', 'is_active' => true]);
                DB::table('employee_reminder_occurrences')->insert(['id' => 1, 'reminder_id' => 1, 'employee_id' => 1,
                    'scheduled_at' => now()->subMinute(), 'status' => 'pending']);
            });
        }
    }

    public function test_operational_reminder_worker_commits_once_only_for_its_store_without_legacy_delivery(): void
    {
        $this->seedDueReminder();
        $transport = \Mockery::mock(ExternalDelivery::class);
        $transport->shouldNotReceive('push');
        $this->app->instance(ExternalDelivery::class, $transport);
        $run = $this->dueReminderRun('reminder-tick-1');
        app(TaskRuns::class)->execute($run->store_id, $run->id);
        app(TaskRuns::class)->execute($run->store_id, $run->id);
        $next = $this->dueReminderRun('reminder-tick-2');
        app(TaskRuns::class)->execute($next->store_id, $next->id);
        $this->assertSame(2, DB::connection('platform')->table('platform_task_runs')->where('status', 'succeeded')->count());
        $this->assertSame(1, $this->countRows('employee_notifications'));
        $this->assertSame(1, $this->countRows('employee_push_outbox'));
        $this->assertSame(1, $this->countRows('employee_reminder_histories'));
        $this->assertSame(0, $this->countRows('employee_notifications', 'b'));
        $this->assertNotNull($this->anchors['a']->query('SELECT notified_at FROM employee_reminder_occurrences')->fetchColumn());
        $this->assertNull($this->anchors['b']->query('SELECT notified_at FROM employee_reminder_occurrences')->fetchColumn());
    }

    public function test_operational_reminder_outbox_failure_rolls_back_all_effects_and_is_not_retried_blindly(): void
    {
        $this->seedDueReminder();
        $this->anchors['a']->exec("CREATE TRIGGER reject_reminder_push BEFORE INSERT ON employee_push_outbox BEGIN SELECT RAISE(ABORT, 'synthetic-reminder-outbox-failure'); END");
        $run = $this->dueReminderRun('reminder-failure');
        app(TaskRuns::class)->execute($run->store_id, $run->id);
        app(TaskRuns::class)->execute($run->store_id, $run->id);
        $state = DB::connection('platform')->table('platform_task_runs')->where('id', $run->id)->first();
        $this->assertSame('unknown', $state->status);
        $this->assertSame('runtime_command_failed', $state->error_code);
        $this->assertSame(1, (int) $state->attempts);
        foreach (['employee_notifications', 'employee_push_outbox', 'employee_reminder_histories'] as $table) {
            $this->assertSame(0, $this->countRows($table));
        }
        $this->assertNull($this->anchors['a']->query('SELECT notified_at FROM employee_reminder_occurrences')->fetchColumn());
    }

    public function test_bounded_delivery_can_claim_durable_push_without_growing_the_laravel_queue(): void
    {
        app(TenantExecution::class)->run($this->stores['a'], fn () => app(EmployeeNotificationService::class)
            ->create(EmployeeDetail::findOrFail(1), 'employee_operational_reminder', 'Synthetic reminder', 'Private'));
        $this->assertSame(1, app(BusinessPushOutbox::class)->dispatch($this->stores['a'], enqueue: false));
        $this->assertSame(0, app(BusinessPushOutbox::class)->dispatch($this->stores['a'], enqueue: false));
        $this->assertSame(0, DB::connection('platform')->table('platform_jobs')->count());
        $run = DB::connection('platform')->table('platform_task_runs')->sole();
        $this->assertSame('queued', $run->status);
        $this->assertNull($run->dispatched_at);
        $transport = \Mockery::mock(ExternalDelivery::class);
        $transport->shouldReceive('push')->once()->andReturnNull();
        $this->app->instance(ExternalDelivery::class, $transport);
        app(TaskRuns::class)->execute($run->store_id, $run->id);
        app(TaskRuns::class)->execute($run->store_id, $run->id);
        $this->assertSame('succeeded', DB::connection('platform')->table('platform_task_runs')->value('status'));
        $this->assertSame(0, DB::connection('platform')->table('platform_jobs')->count());
    }

    public function test_employee_support_push_and_realtime_use_only_scoped_sessions_without_legacy_events_or_text(): void
    {
        config()->set('platform.storefront_support_enabled', true);
        config()->set('platform_runtime.realtime_delivery_enabled', true);
        app(IntegrationConnections::class)->save($this->stores['a']->id, 'pusher',
            ['app_id' => '123', 'key' => 'synthetickey', 'secret' => 'syntheticsecret', 'cluster' => 'ap2'], true);
        \Illuminate\Support\Facades\Event::fake([\App\Events\Support\SupportMessageCreated::class, \App\Events\Support\SupportConversationRead::class]);
        $realtime = new class extends \App\Tenancy\Runtime\SupportRealtime {
            public array $sent = [];
            protected function publish(array $settings, array $channels, array $payload): void { $this->sent[] = [$channels, $payload]; }
        };
        $this->app->instance(\App\Tenancy\Runtime\SupportRealtime::class, $realtime);
        $headers = ['Authorization' => 'Bearer '.$this->employeeToken, 'X-Operation-ID' => (string) Str::uuid()];
        $created = $this->postJson('/api/platform-employee-support/conversations', ['message' => 'Sensitive private employee text'], $headers)->assertCreated();
        $thread = $created->json('conversation.id');
        $this->assertSame(1, $this->countRows('employee_push_outbox'));
        $this->assertSame(0, DB::connection('platform')->table('platform_jobs')->count());
        $this->assertCount(1, $realtime->sent);
        [$channels, $payload] = $realtime->sent[0];
        $this->assertCount(2, $channels); // employee and technical-support owner, never customer/other shop
        foreach ($channels as $channel) {
            $this->assertStringStartsWith('private-rp-v1-testing-'.$this->stores['a']->id.'-admin-', $channel);
        }
        $this->assertSame(['schema', 'store_id', 'event_id', 'type'], array_keys($payload));
        $this->assertStringNotContainsString('Sensitive', json_encode($payload));
        $reply = $this->postJson('/api/platform-employee-support/conversations/'.$thread.'/messages',
            ['message' => 'Sensitive private support text', 'client_message_id' => (string) Str::uuid()],
            ['Authorization' => 'Bearer '.$this->tokens['a'], 'X-Operation-ID' => (string) Str::uuid()])->assertCreated();
        $this->assertSame(2, $this->countRows('employee_push_outbox'));
        $this->assertSame(0, $this->countRows('employee_push_outbox', 'b'));
        $reactionPath = '/api/platform-employee-support/conversations/'.$thread.'/messages/'.$reply->json('support_message.id').'/reaction';
        $this->postJson($reactionPath, ['reaction' => '👍'], ['Authorization' => 'Bearer '.$this->employeeToken, 'X-Operation-ID' => (string) Str::uuid()])->assertOk();
        $this->assertSame(3, $this->countRows('employee_push_outbox'));
        $this->postJson($reactionPath, ['reaction' => '👍'], ['Authorization' => 'Bearer '.$this->employeeToken, 'X-Operation-ID' => (string) Str::uuid()])->assertOk();
        $this->assertSame(3, $this->countRows('employee_push_outbox'));
        foreach ($this->anchors['a']->query('SELECT encrypted_payload FROM employee_push_outbox')->fetchAll(\PDO::FETCH_COLUMN) as $encrypted) {
            $this->assertStringNotContainsString('Sensitive', Crypt::decryptString($encrypted));
        }
        \Illuminate\Support\Facades\Event::assertNotDispatched(\App\Events\Support\SupportMessageCreated::class);
        \Illuminate\Support\Facades\Event::assertNotDispatched(\App\Events\Support\SupportConversationRead::class);
        app(TenantExecution::class)->run($this->stores['a'], fn () => $this->assertCount(2, $realtime->recipients($this->stores['a']->id, 20, 'employee')));
        StoreMembership::where('store_id', $this->stores['a']->id)->where('platform_user_id', $this->staff->id)->update(['status' => 'suspended']);
        app(TenantExecution::class)->run($this->stores['a'], fn () => $this->assertCount(1, $realtime->recipients($this->stores['a']->id, 20, 'employee')));
        try {
            app(TenantExecution::class)->run($this->stores['a'], fn () => $realtime->recipients($this->stores['b']->id, 20, 'employee'));
            $this->fail('A mismatched store context must not produce channels.');
        } catch (\App\Tenancy\Operations\OperationFailed $error) {
            $this->assertSame('support_store_context_required', $error->getMessage());
        }
    }
}
