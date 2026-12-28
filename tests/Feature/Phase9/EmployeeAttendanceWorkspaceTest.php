<?php

namespace Tests\Feature\Phase9;

use App\Models\AdminDeviceToken;
use App\Models\Platform\PlatformUser;
use App\Models\Platform\StoreMembership;
use App\Models\Platform\Subscription;
use App\Models\User;
use App\Tenancy\Operations\TenantExecution;
use App\Tenancy\StoreTokenIssuer;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\EmployeeWorkspaceSchema;
use Tests\Support\Phase8StorefrontTestCase;

class EmployeeAttendanceWorkspaceTest extends Phase8StorefrontTestCase
{
    private string $adminToken;

    protected function setUp(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-29 09:00:00', 'Asia/Hebron'));
        parent::setUp();
        Subscription::query()->toBase()->update(['starts_at' => '2026-11-20', 'ends_at' => '2026-12-10']);
        foreach ($this->stores as $key => $store) {
            EmployeeWorkspaceSchema::create($this->anchors[$key]);
            // MySQL DATE truncates the timestamp emitted by Eloquent's date
            // cast. SQLite TEXT needs that production dialect behavior here.
            foreach (['employee_attendances' => 'date', 'employee_attendance_scans' => 'work_date'] as $table => $dateColumn) {
                $this->anchors[$key]->exec("CREATE TRIGGER date_{$table} AFTER INSERT ON {$table} BEGIN UPDATE {$table} SET {$dateColumn}=substr(NEW.{$dateColumn},1,10) WHERE id=NEW.id; END");
            }
            app(TenantExecution::class)->run($store, function () use ($key) {
                (require database_path('migrations/2026_11_29_000001_create_employee_attendance_requests_table.php'))->up();
                User::forceCreate(['id' => 1, 'name' => 'Admin '.$key, 'email' => 'admin-'.$key.'@example.test', 'type' => 'admin', 'password' => Hash::make('synthetic-only')]);
                foreach ([2, 3] as $id) {
                    User::forceCreate(['id' => $id, 'name' => 'Employee '.$key.' '.$id, 'email' => 'staff-'.$key.$id.'@example.test', 'type' => 'employee', 'password' => Hash::make('synthetic-only')]);
                    DB::table('employee_details')->insert(['id' => $id - 1, 'user_id' => $id, 'is_suspended' => false, 'salary' => 2000, 'debts' => 0,
                        'number_of_work_hours' => 8, 'hour_work_price' => 20, 'weekly_days_off' => '["friday"]']);
                }
                DB::table('attendace_qrs')->insert(['id' => 1, 'code_text' => 'test-qr-'.$key, 'file_name' => 'unused.png', 'created_at' => now(), 'updated_at' => now()]);
            });
            $this->memberships[$key]->update(['tenant_user_id' => 2, 'role' => 'employee']);
            $this->tokens[$key] = app(StoreTokenIssuer::class)->issue($this->owner, $this->memberships[$key]);
        }
        $admin = PlatformUser::create(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'synthetic-only', 'status' => 'active']);
        $member = StoreMembership::create(['store_id' => $this->stores['a']->id, 'platform_user_id' => $admin->id, 'tenant_user_id' => 1, 'role' => 'owner', 'status' => 'active']);
        $this->adminToken = app(StoreTokenIssuer::class)->issue($admin, $member);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function scan(string $key, string $id, ?string $code = null, array $extra = [])
    {
        return $this->postJson('/api/qr-scan', ['qr_data' => $code ?? 'test-qr-'.$key, 'request_id' => $id] + $extra,
            ['Authorization' => 'Bearer '.$this->tokens[$key], 'X-Store-ID' => $this->stores[$key]->id]);
    }

    private function history(string $key, string $query = '')
    {
        return $this->getJson('/api/employee/my/attendance/history'.$query,
            ['Authorization' => 'Bearer '.$this->tokens[$key], 'X-Store-ID' => $this->stores[$key]->id]);
    }

    private function countRows(string $key, string $table): int
    {
        return (int) $this->anchors[$key]->query('SELECT COUNT(*) FROM '.$table)->fetchColumn();
    }

    private function at(string $time): void
    {
        Carbon::setTestNow(Carbon::parse($time, 'Asia/Hebron'));
        foreach ($this->memberships as $key => $membership) {
            $this->tokens[$key] = app(StoreTokenIssuer::class)->issue($this->owner, $membership);
        }
    }

    public function test_qr_replay_never_turns_a_checkin_into_checkout_and_legacy_totals_are_preserved(): void
    {
        $id = (string) Str::uuid();
        $first = $this->scan('a', $id)->assertOk()->assertJsonPath('status', 'success')->assertJsonPath('scan', 'in')->assertJsonPath('employee_id', 1)->json();
        $this->assertSame(1, $this->countRows('a', 'admin_notifications'));
        $this->assertSame(1, $this->countRows('a', 'employee_activity_logs'));
        $this->at('2026-11-29 11:00:00');
        $this->assertSame($first, $this->scan('a', $id)->assertOk()->json());
        $this->assertSame(1, $this->countRows('a', 'employee_attendance_scans'));
        $this->at('2026-11-29 13:00:00');
        $this->scan('a', (string) Str::uuid())->assertJsonPath('scan', 'out')->assertJsonPath('day_worked_minutes', 240)->assertJsonPath('normal_salary', '80.00');
        $this->history('a', '?from_date=2026-11-29&to_date=2026-11-29')->assertOk()->assertJsonPath('status', 'success')
            ->assertJsonPath('employee.id', 1)->assertJsonPath('employee.currently_in_today', false)->assertJsonPath('days.0.worked_minutes', 240);
        $this->assertSame(0, $this->countRows('b', 'employee_attendance_scans'));
        $this->assertSame('2000', (string) $this->anchors['a']->query('SELECT salary FROM employee_details WHERE id=1')->fetchColumn());
    }

    public function test_colliding_employee_ids_and_request_ids_stay_in_their_store(): void
    {
        $id = (string) Str::uuid();
        $this->scan('a', $id)->assertJsonPath('scan', 'in');
        $this->scan('b', $id, 'test-qr-a')->assertJsonPath('status', 'error');
        $this->assertSame(0, $this->countRows('b', 'employee_attendance_scans'));
        $this->scan('b', $id)->assertJsonPath('scan', 'in');
        foreach (['a', 'b'] as $key) {
            $this->history($key)->assertJsonPath('employee.name', 'Employee '.$key.' 2')->assertJsonPath('employee.currently_in_today', true);
            $this->assertSame(1, $this->countRows($key, 'employee_attendance_requests'));
        }
        $this->getJson('/api/employee/my/attendance/history', ['Authorization' => 'Bearer '.$this->tokens['a'], 'X-Store-ID' => $this->stores['b']->id])->assertForbidden();
    }

    public function test_employee_selectors_owner_legacy_tokens_and_missing_replay_keys_are_rejected_without_writes(): void
    {
        foreach (['employee_id', 'user_id', 'id', 'employeeId', 'UserId', 'tenant_user_id'] as $selector) {
            $this->scan('a', (string) Str::uuid(), extra: [$selector => 3])->assertForbidden();
            $this->history('a', '?'.$selector.'=3')->assertForbidden();
        }
        $this->postJson('/api/qr-scan', ['qr_data' => 'test-qr-a'], ['Authorization' => 'Bearer '.$this->tokens['a']])->assertUnprocessable();
        $this->postJson('/api/qr-scan', ['qr_data' => 'test-qr-a', 'request_id' => (string) Str::uuid()], ['Authorization' => 'Bearer '.$this->adminToken])->assertForbidden();
        $this->getJson('/api/employee/my/attendance/history', ['Authorization' => 'Bearer 1|legacy-sanctum'])->assertUnauthorized();
        $this->assertSame(0, $this->countRows('a', 'employee_attendance_scans'));
        $this->assertSame(0, $this->countRows('a', 'employee_attendance_requests'));
    }

    public function test_bad_history_ranges_and_reused_keys_for_different_payloads_fail_closed(): void
    {
        foreach (['?from_date=2020-01-01&to_date=2026-11-29', '?from_date=2026-11-30&to_date=2026-11-29', '?from_date=tomorrow'] as $query) {
            $this->history('a', $query)->assertUnprocessable();
        }
        $id = (string) Str::uuid();
        $this->scan('a', $id)->assertJsonPath('status', 'success');
        $this->scan('a', $id, 'different')->assertStatus(409)->assertJsonPath('code', 'attendance_request_conflict');
        $this->assertSame(1, $this->countRows('a', 'employee_attendance_scans'));
        $this->anchors['a']->exec('UPDATE employee_details SET is_suspended=1 WHERE id=1');
        $this->scan('a', (string) Str::uuid())->assertForbidden();
    }

    public function test_midnight_checkout_and_pending_overtime_keep_original_policy(): void
    {
        $this->at('2026-11-28 23:00:00');
        $this->scan('a', (string) Str::uuid())->assertOk()->assertJsonPath('scan', 'in');
        $this->at('2026-11-29 01:00:00');
        $this->scan('a', (string) Str::uuid())->assertJsonPath('day_worked_minutes', 120)->assertJsonPath('scan', 'out');
        $this->assertSame('2026-11-28', $this->anchors['a']->query('SELECT work_date FROM employee_attendance_scans ORDER BY id DESC LIMIT 1')->fetchColumn());
        $this->at('2026-11-29 09:00:00');
        $this->scan('a', (string) Str::uuid())->assertJsonPath('scan', 'in');
        $this->at('2026-11-29 18:00:00');
        $this->scan('a', (string) Str::uuid())->assertJsonPath('scan', 'out')->assertJsonPath('day_worked_minutes', 540);
        $this->assertSame(1, $this->countRows('a', 'employee_attendance_overtime_requests'));
        $this->assertSame(0, (int) $this->anchors['a']->query("SELECT overtime_minutes FROM employee_attendances WHERE date='2026-11-29'")->fetchColumn());
    }

    public function test_history_preserves_actual_minutes_and_applies_checkout_grace_once(): void
    {
        $this->anchors['a']->exec("UPDATE employee_details SET start_work_time='09:00:00', end_work_time='17:00:00' WHERE id=1");
        $this->scan('a', (string) Str::uuid())->assertJsonPath('scan', 'in');
        $this->at('2026-11-29 17:10:00');
        $this->scan('a', (string) Str::uuid())->assertJsonPath('scan', 'out');

        $this->history('a', '?from_date=2026-11-29&to_date=2026-11-29')->assertOk()
            ->assertJsonPath('days.0.actual_worked_minutes', 490)
            ->assertJsonPath('days.0.calculated_worked_minutes', 480);
    }

    public function test_employee_correction_waits_for_an_authorized_review_and_preserves_breaks(): void
    {
        foreach ($this->stores as $store) {
            app(TenantExecution::class)->run($store, function () {
                (require database_path('migrations/2026_11_29_000002_create_employee_operation_requests_table.php'))->up();
                (require database_path('migrations/2026_12_28_120000_create_employee_attendance_corrections_table.php'))->up();
            });
        }
        $this->scan('a', (string) Str::uuid())->assertJsonPath('scan', 'in');
        $this->at('2026-11-29 12:00:00');
        $this->scan('a', (string) Str::uuid())->assertJsonPath('scan', 'out');
        $this->at('2026-11-29 13:00:00');
        $this->scan('a', (string) Str::uuid())->assertJsonPath('scan', 'in');
        $this->at('2026-11-29 18:00:00');
        $payload = ['work_date' => '2026-11-29', 'check_in' => '08:45', 'check_out' => '17:15', 'next_day' => false, 'reason' => 'Missing final scan'];
        $admin = PlatformUser::query()->where('email', 'admin@example.test')->sole();
        $member = StoreMembership::query()->where('platform_user_id', $admin->id)->sole();
        $adminToken = app(StoreTokenIssuer::class)->issue($admin, $member);
        $headers = fn (string $token) => ['Authorization' => 'Bearer '.$token, 'X-Operation-ID' => (string) Str::uuid()];
        $id = $this->postJson('/api/employee/attendance-corrections', $payload, $headers($this->tokens['a']))
            ->assertCreated()->json('id');
        $this->assertSame(3, $this->countRows('a', 'employee_attendance_scans'));
        $this->postJson('/api/employee/attendance-corrections', $payload, $headers($this->tokens['a']))->assertConflict();
        $review = '/api/admin/attendance-corrections/'.$id.'/review';
        $this->postJson($review, ['decision' => 'approved'], $headers($this->tokens['a']))->assertForbidden();
        $this->getJson('/api/employee/attendance-corrections', $headers($this->tokens['b']))->assertOk()->assertJsonCount(0, 'corrections');
        $this->getJson('/api/admin/attendance-corrections?employee_id=1', $headers($adminToken))
            ->assertOk()->assertJsonPath('corrections.0.status', 'pending');
        $this->anchors['a']->exec("INSERT INTO employee_salary_periods (employee_id, salary_month, gross_entitlement, remaining) VALUES (1, '2026-11-01', 400, 200)");
        $approvalHeaders = $headers($adminToken);
        $this->postJson($review, ['decision' => 'approved'], $approvalHeaders)->assertOk()->assertJsonPath('payroll_issued', true);
        $this->postJson($review, ['decision' => 'approved'], $approvalHeaders)->assertOk();
        $this->assertSame(200.0, (float) $this->anchors['a']->query('SELECT remaining FROM employee_salary_periods')->fetchColumn());
        $this->assertSame(4, $this->countRows('a', 'employee_attendance_scans'));
        $this->assertSame(1, $this->countRows('a', 'employee_attendance_adjustments'));
        $this->history('a', '?from_date=2026-11-29&to_date=2026-11-29')
            ->assertOk()->assertJsonPath('days.0.actual_worked_minutes', 450)
            ->assertJsonPath('days.0.away_minutes', 60);
        $this->getJson('/api/employee/attendance-corrections', $headers($this->tokens['a']))
            ->assertOk()->assertJsonPath('corrections.0.status', 'approved');

        $staleId = $this->postJson('/api/employee/attendance-corrections', $payload, $headers($this->tokens['a']))
            ->assertCreated()->json('id');
        $this->anchors['a']->exec('UPDATE employee_attendances SET worked_minutes=455 WHERE employee_id=1');
        $staleReview = '/api/admin/attendance-corrections/'.$staleId.'/review';
        $this->postJson($staleReview, ['decision' => 'approved'], $headers($adminToken))->assertConflict();
        $this->postJson($staleReview, ['decision' => 'rejected', 'review_note' => 'Attendance already updated'], $headers($adminToken))->assertOk();
        $this->getJson('/api/employee/attendance-corrections', $headers($this->tokens['a']))
            ->assertOk()->assertJsonPath('corrections.0.status', 'rejected')
            ->assertJsonPath('corrections.0.review_note', 'Attendance already updated');
    }

    public function test_failure_to_persist_the_replay_result_rolls_back_the_scan_and_attendance(): void
    {
        $this->anchors['a']->exec("CREATE TRIGGER reject_request BEFORE INSERT ON employee_attendance_requests BEGIN SELECT RAISE(ABORT, 'synthetic-request-failure'); END");
        $this->scan('a', (string) Str::uuid())->assertStatus(500)->assertDontSee('synthetic-request-failure');
        foreach (['employee_attendance_scans', 'employee_attendances', 'employee_activity_logs', 'admin_notifications', 'employee_attendance_requests'] as $table) {
            $this->assertSame(0, $this->countRows('a', $table), $table.' must roll back');
        }
    }

    public function test_replay_key_belongs_to_the_employee_even_after_an_account_change(): void
    {
        $id = (string) Str::uuid();
        $this->scan('a', $id)->assertJsonPath('scan', 'in');
        $this->memberships['a']->update(['tenant_user_id' => 3]);
        $this->tokens['a'] = app(StoreTokenIssuer::class)->issue($this->owner, $this->memberships['a']);
        $this->scan('a', $id)->assertStatus(409)->assertJsonPath('code', 'attendance_request_conflict');
        $this->history('a')->assertJsonPath('employee.id', 2)->assertJsonCount(0, 'days');
        $this->assertSame(1, $this->countRows('a', 'employee_attendance_scans'));
    }

    public function test_a_copied_legacy_admin_device_token_cannot_send_an_attendance_push(): void
    {
        config()->set('platform_runtime.enabled', true);
        app(TenantExecution::class)->run($this->stores['a'], function () {
            AdminDeviceToken::create(['user_id' => 1, 'fcm_token' => 'synthetic-legacy-token', 'platform' => 'android']);
        });
        $this->scan('a', (string) Str::uuid())->assertJsonPath('status', 'success');
        $this->assertSame(1, $this->countRows('a', 'admin_notifications'));
        $this->assertSame(0, DB::connection('platform')->table('platform_task_runs')->count());
        Http::assertNothingSent();
    }

    public function test_missing_attendance_migration_closes_the_write_path_without_partial_changes(): void
    {
        $this->anchors['a']->exec('ALTER TABLE employee_attendance_requests RENAME TO unavailable_requests');
        $this->scan('a', (string) Str::uuid())->assertStatus(503)->assertJsonPath('code', 'employee_attendance_not_ready');
        $this->assertSame(0, $this->countRows('a', 'employee_attendance_scans'));
    }

    public function test_admin_generates_private_store_qr_without_public_files_and_employees_cannot_rotate_it(): void
    {
        $result = $this->getJson('/api/qr-generation', ['Authorization' => 'Bearer '.$this->adminToken])->assertOk()->assertJsonPath('status', 'success')->assertJsonPath('qr_image_url', null);
        $code = $result->json('code_text');
        $this->assertStringStartsWith('rp:'.$this->stores['a']->id.':', $code);
        $this->assertSame('', $this->anchors['a']->query('SELECT file_name FROM attendace_qrs ORDER BY id DESC LIMIT 1')->fetchColumn());
        $this->getJson('/api/qr-history', ['Authorization' => 'Bearer '.$this->adminToken])->assertJsonPath('history.0.code_text', $code)->assertJsonPath('history.0.qr_image_url', null);
        $this->getJson('/api/qr-generation', ['Authorization' => 'Bearer '.$this->tokens['a']])->assertForbidden();
        $this->scan('a', (string) Str::uuid(), $code)->assertJsonPath('scan', 'in');
        $this->scan('b', (string) Str::uuid(), $code)->assertJsonPath('status', 'error');
        $this->assertSame(1, $this->countRows('b', 'attendace_qrs'));
    }

    public function test_wifi_settings_and_presence_are_bound_to_the_store_and_employee(): void
    {
        $headers = ['Authorization' => 'Bearer '.$this->adminToken];
        $this->putJson('/api/app/settings', ['employee_allowed_wifi_ssids' => ' Shop A, Shop A '], $headers)->assertJsonPath('status', 'success');
        foreach (['a', 'b'] as $key) {
            $this->postJson('/api/employee/wifi-presence', ['ssid' => 'Shop A', 'connected' => true, 'network_connected' => true, 'connection_type' => 'wifi'],
                ['Authorization' => 'Bearer '.$this->tokens[$key]])->assertJsonPath('status', 'success');
            $this->assertSame($key === 'a' ? 1 : 0, (int) $this->anchors[$key]->query('SELECT wifi_connected FROM employee_details WHERE id=1')->fetchColumn());
            $this->assertSame(1, $this->countRows($key, 'employee_wifi_presence_logs'));
            $this->assertSame(0, (int) $this->anchors[$key]->query('SELECT COALESCE(wifi_connected,0) FROM employee_details WHERE id=2')->fetchColumn());
        }
        $this->postJson('/api/employee/wifi-presence', ['employee_id' => 2, 'ssid' => 'Shop A', 'connected' => true], ['Authorization' => 'Bearer '.$this->tokens['a']])->assertForbidden();
        $this->putJson('/api/app/settings', ['employee_allowed_wifi_ssids' => 'Foreign'], ['Authorization' => 'Bearer '.$this->tokens['a']])->assertForbidden();
        $this->putJson('/api/app/settings', ['shiply' => ['shiply_enabled' => true]], $headers)->assertUnprocessable();
    }

    public function test_missing_shiply_does_not_break_settings_or_inherit_global_wifi_names(): void
    {
        config()->set('employee_wifi.allowed_ssids', ['legacy-global-ssid']);
        $this->getJson('/api/app/settings', ['Authorization' => 'Bearer '.$this->tokens['b']])->assertOk()->assertJsonPath('status', 'success')
            ->assertJsonPath('settings.shiply.shiply_enabled', false)->assertJsonPath('settings.employee_allowed_wifi_ssids', '');
        $this->postJson('/api/employee/wifi-presence', ['ssid' => 'legacy-global-ssid', 'connected' => true], ['Authorization' => 'Bearer '.$this->tokens['b']])->assertJsonPath('status', 'success');
        $this->assertSame(0, (int) $this->anchors['b']->query('SELECT wifi_connected FROM employee_details WHERE id=1')->fetchColumn());
    }

    public function test_delegated_attendance_permission_is_preserved_without_granting_other_store_access(): void
    {
        app(TenantExecution::class)->run($this->stores['a'], function () {
            DB::table('permissions')->insert(['id' => 22, 'name' => 'Attendance', 'name_en' => 'Employees Attendance Manage']);
            DB::table('employee_permissions')->insert(['employee_id' => 1, 'permission_id' => 22]);
        });
        $this->getJson('/api/qr-generation', ['Authorization' => 'Bearer '.$this->tokens['a']])->assertJsonPath('status', 'success');
        $this->getJson('/api/qr-generation', ['Authorization' => 'Bearer '.$this->tokens['b']])->assertForbidden();
        $this->assertSame(1, $this->countRows('b', 'attendace_qrs'));
    }
}
