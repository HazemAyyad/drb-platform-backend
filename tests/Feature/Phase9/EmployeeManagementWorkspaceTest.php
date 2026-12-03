<?php

namespace Tests\Feature\Phase9;

use App\Models\Platform\PlatformUser;
use App\Models\Platform\StoreMembership;
use App\Models\User;
use App\Tenancy\Operations\TenantExecution;
use App\Tenancy\StoreTokenIssuer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EmployeeWorkspaceSchema;
use Tests\Support\Phase8StorefrontTestCase;

class EmployeeManagementWorkspaceTest extends Phase8StorefrontTestCase
{
    private string $staffToken;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ($this->stores as $key => $store) {
            EmployeeWorkspaceSchema::create($this->anchors[$key]);
            // The metadata fixture intentionally omits MySQL defaults.
            $this->anchors[$key]->exec('CREATE TRIGGER task_defaults AFTER INSERT ON employee_tasks WHEN NEW.is_canceled IS NULL BEGIN UPDATE employee_tasks SET is_canceled=0 WHERE id=NEW.id; END');
            $this->anchors[$key]->exec('CREATE TRIGGER template_defaults AFTER INSERT ON employee_task_templates WHEN NEW.is_active IS NULL BEGIN UPDATE employee_task_templates SET is_active=1 WHERE id=NEW.id; END');
            app(TenantExecution::class)->run($store, function () use ($key) {
                (require database_path('migrations/2026_11_29_000002_create_employee_operation_requests_table.php'))->up();
                User::forceCreate(['id' => 1, 'name' => 'Owner '.$key, 'email' => 'owner@'.$key.'.test', 'type' => 'admin', 'password' => 'unused']);
                User::forceCreate(['id' => 2, 'name' => 'Staff '.$key, 'email' => 'staff@'.$key.'.test', 'type' => 'employee', 'password' => 'unused']);
                DB::table('employee_details')->insert(['id' => 1, 'user_id' => 2, 'is_suspended' => false, 'salary' => 0, 'debts' => 100,
                    'number_of_work_hours' => 8, 'hour_work_price' => 20, 'overtime_work_price' => 30, 'weekly_days_off' => '["friday"]']);
                DB::table('permissions')->insert([['id' => 1, 'name' => 'Tasks', 'name_en' => 'Employee Tasks'], ['id' => 2, 'name' => 'Edit', 'name_en' => 'Edit Employee Task']]);
                DB::table('boxes')->insert(['id' => 1, 'name' => 'Synthetic cash', 'type' => 'main', 'total' => 900, 'is_shown' => 1, 'currency' => 'شيكل', 'user_id' => 1]);
                DB::table('employee_attendances')->insert(['id' => 1, 'employee_id' => 1, 'date' => '2026-11-23', 'worked_minutes' => 480, 'required_minutes' => 480, 'overtime_minutes' => 0]);
                DB::table('employee_orders')->insert(['id' => 1, 'employee_id' => 1, 'type' => 'loan', 'status' => 'approved', 'loan_value' => 100, 'created_at' => '2026-11-23 09:00:00']);
            });
        }
        $staff = PlatformUser::create(['name' => 'Staff', 'email' => 'staff@synthetic.test', 'password' => 'unused', 'status' => 'active']);
        $member = StoreMembership::create(['store_id' => $this->stores['a']->id, 'platform_user_id' => $staff->id, 'tenant_user_id' => 2, 'role' => 'employee', 'status' => 'active']);
        $this->staffToken = app(StoreTokenIssuer::class)->issue($staff, $member);
    }

    private function action(string $path, array $body, ?string $id = null, bool $staff = false)
    {
        return $this->postJson('/api/'.$path, $body, ['Authorization' => 'Bearer '.($staff ? $this->staffToken : $this->tokens['a']), 'X-Operation-ID' => $id ?? (string) Str::uuid()]);
    }

    private function rows(string $table, string $store = 'a'): int
    {
        return (int) $this->anchors[$store]->query('SELECT COUNT(*) FROM '.$table)->fetchColumn();
    }

    private function task(): array
    {
        return ['name' => 'Assigned task', 'employee_id' => 1, 'points' => 5, 'task_recurrence' => 'noRepeat', 'start_time' => now()->subHour()->toDateTimeString(), 'end_time' => now()->addHour()->toDateTimeString()];
    }

    private function grant(int $permission): void
    {
        $this->anchors['a']->exec('INSERT INTO employee_permissions(employee_id,permission_id) VALUES(1,'.$permission.')');
    }

    public function test_manual_attendance_edit_is_replay_safe_without_touching_other_shop_or_cash(): void
    {
        $body = ['work_date' => '2026-11-23', 'check_in_at' => '2026-11-23 08:00:00', 'check_out_at' => '2026-11-23 16:00:00'];
        $headers = ['Authorization' => 'Bearer '.$this->tokens['a'], 'X-Store-ID' => $this->stores['a']->id, 'X-Operation-ID' => (string) Str::uuid()];
        $this->putJson('/api/admin/employees/1/attendance/day', $body, $headers)->assertJsonPath('status', 'success');
        $first = $this->anchors['a']->query('SELECT worked_minutes FROM employee_attendances WHERE id=1')->fetchColumn();
        $this->putJson('/api/admin/employees/1/attendance/day', $body, $headers)->assertJsonPath('status', 'success');
        $this->assertSame((int) $first, (int) $this->anchors['a']->query('SELECT worked_minutes FROM employee_attendances WHERE id=1')->fetchColumn());
        $this->assertSame(480, (int) $this->anchors['b']->query('SELECT worked_minutes FROM employee_attendances WHERE id=1')->fetchColumn());
        $this->assertSame(900.0, (float) $this->anchors['a']->query('SELECT total FROM boxes WHERE id=1')->fetchColumn());
        $this->assertSame(100.0, (float) $this->anchors['a']->query('SELECT debts FROM employee_details WHERE id=1')->fetchColumn());
        $this->putJson('/api/admin/employees/1/attendance/day', $body, ['Authorization' => 'Bearer '.$this->staffToken, 'X-Operation-ID' => (string) Str::uuid()])->assertForbidden();
    }

    public function test_task_management_requires_both_permissions_and_keeps_pause_and_progress(): void
    {
        $this->action('create/employee/task', $this->task(), staff: true)->assertForbidden();
        $this->grant(1);
        $nonce = (string) Str::uuid();
        $body = $this->task();
        $created = $this->action('create/employee/task', $body, $nonce, staff: true)->assertJsonPath('status', 'success');
        $this->action('create/employee/task', $body, $nonce, staff: true)->assertJsonPath('employee_task_id', $created->json('employee_task_id'));
        $this->assertSame(1, $this->rows('employee_tasks'));
        $this->assertSame(0, $this->rows('employee_tasks', 'b'));
        $id = $created->json('employee_task_id');
        $this->action('employee/task/pause', ['employee_task_id' => $id, 'is_paused' => true], staff: true)->assertForbidden();
        $this->grant(2);
        $this->action('employee/task/pause', ['employee_task_id' => $id, 'is_paused' => true], staff: true)->assertJsonPath('status', 'success');
        $this->action('employee/task/start', ['employee_task_id' => $id], staff: true)->assertForbidden();
        $this->action('employee/task/pause', ['employee_task_id' => $id, 'is_paused' => false])->assertJsonPath('status', 'success');
        $this->action('employee/task/start', ['employee_task_id' => $id], staff: true)->assertJsonPath('status', 'success');
        $this->assertSame('in_progress', $this->anchors['a']->query('SELECT status FROM employee_tasks')->fetchColumn());
    }

    public function test_payroll_uses_original_attendance_advances_expense_and_cash_once(): void
    {
        $preview = $this->action('payroll/preview', ['month' => '2026-11', 'employee_ids' => [1]])->assertJsonPath('status', 'success');
        $this->assertSame(160.0, (float) $preview->json('employees.0.gross_entitlement'));
        $this->assertSame(60.0, (float) $preview->json('employees.0.remaining'));
        $pay = ['month' => '2026-11', 'box_id' => 1, 'items' => [['employee_id' => 1, 'amount_paid' => 60]]];
        $this->action('payroll/pay', $pay, staff: true)->assertForbidden();
        $nonce = (string) Str::uuid();
        $this->action('payroll/pay', $pay, $nonce)->assertJsonPath('status', 'success');
        $this->action('payroll/pay', $pay, $nonce)->assertJsonPath('status', 'success');
        $this->action('payroll/pay', $pay)->assertStatus(422);
        $this->assertSame(840, (int) $this->anchors['a']->query('SELECT total FROM boxes WHERE id=1')->fetchColumn());
        $this->assertSame(0, (int) $this->anchors['a']->query('SELECT debts FROM employee_details WHERE id=1')->fetchColumn());
        foreach (['salary_payment_batches', 'salary_payment_items', 'employee_salary_periods', 'employee_advance_applications', 'expenses', 'box_logs'] as $table) {
            $this->assertSame(1, $this->rows($table), $table);
        }
        $this->assertSame(900, (int) $this->anchors['b']->query('SELECT total FROM boxes WHERE id=1')->fetchColumn());
        $this->assertSame(0, $this->rows('salary_payment_items', 'b'));
    }

    public function test_failed_payroll_ledger_restores_all_financial_rows_and_cash(): void
    {
        $this->anchors['a']->exec("CREATE TRIGGER reject_payroll BEFORE INSERT ON employee_operation_requests BEGIN SELECT RAISE(ABORT,'rollback'); END");
        $this->action('payroll/pay', ['month' => '2026-11', 'box_id' => 1, 'items' => [['employee_id' => 1, 'amount_paid' => 60]]])->assertStatus(500);
        foreach (['salary_payment_batches', 'salary_payment_items', 'employee_salary_periods', 'employee_advance_applications', 'expenses', 'box_logs', 'employee_notifications'] as $table) {
            $this->assertSame(0, $this->rows($table), $table);
        }
        $this->assertSame(900, (int) $this->anchors['a']->query('SELECT total FROM boxes WHERE id=1')->fetchColumn());
        $this->assertSame(100, (int) $this->anchors['a']->query('SELECT debts FROM employee_details WHERE id=1')->fetchColumn());
    }

    public function test_v2_template_creation_keeps_its_subtasks_and_does_not_regenerate_on_replay(): void
    {
        $body = array_merge($this->task(), ['task_recurrence' => 'oneTimePersistent', 'sub_employee_tasks' => [['name' => 'Part', 'bonus_points' => 2]]]);
        $nonce = (string) Str::uuid();
        $created = $this->action('create/employee/task/v2', $body, $nonce)->assertJsonPath('status', 'success');
        $this->assertSame(1, $created->json('occurrences_created'));
        $this->action('create/employee/task/v2', $body, $nonce)->assertJsonPath('template_id', $created->json('template_id'));
        $this->assertSame(1, $this->rows('employee_task_templates'));
        $this->assertSame(1, $this->rows('employee_task_occurrences'));
        $this->assertSame(1, $this->rows('employee_task_occurrence_subtasks'));
        $this->assertSame(0, $this->rows('employee_task_templates', 'b'));
    }

    public function test_management_reads_keep_tenant_scope_and_do_not_grant_ordinary_employee_financial_access(): void
    {
        foreach (['employees', 'all/permissions', 'payroll/employees', 'payroll/boxes', 'payroll/periods', 'employee/ongoing/tasks'] as $path) {
            $this->getJson('/api/'.$path, ['Authorization' => 'Bearer '.$this->tokens['a']])->assertJsonPath('status', 'success');
        }
        $this->getJson('/api/payroll/employees', ['Authorization' => 'Bearer '.$this->tokens['b']])->assertJsonPath('employees.0.name', 'Staff b');
        $this->getJson('/api/payroll/employees', ['Authorization' => 'Bearer '.$this->staffToken])->assertForbidden();
        $this->getJson('/api/employees', ['Authorization' => 'Bearer '.$this->staffToken])->assertForbidden();
        $this->grant(1);
        $this->getJson('/api/employees', ['Authorization' => 'Bearer '.$this->staffToken])->assertJsonPath('employees.0.employee_name', 'Staff a');
    }
}
