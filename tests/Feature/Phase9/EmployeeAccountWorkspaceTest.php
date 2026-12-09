<?php

namespace Tests\Feature\Phase9;

use App\Models\Platform\PlatformAuditLog;
use App\Models\Platform\PlatformUser;
use App\Models\Platform\StoreMembership;
use App\Models\User;
use App\Services\Platform\EmployeeAccountWorkspace;
use App\Tenancy\Operations\TenantExecution;
use App\Tenancy\StoreTokenIssuer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Support\EmployeeWorkspaceSchema;
use Tests\Support\Phase8StorefrontTestCase;

class EmployeeAccountWorkspaceTest extends Phase8StorefrontTestCase
{
    private PlatformUser $staff;

    private StoreMembership $staffMember;

    private string $staffToken;

    private array $hashes = [];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        foreach ($this->stores as $key => $store) {
            EmployeeWorkspaceSchema::create($this->anchors[$key]);
            $marker = $this->anchors[$key]->prepare('INSERT INTO _retail_platform_identity VALUES(?,?)');
            $marker->execute([$store->id, (string) Str::uuid()]);
            app(TenantExecution::class)->run($store, function () use ($key) {
                (require database_path('migrations/2026_11_29_000002_create_employee_operation_requests_table.php'))->up();
                (require database_path('migrations/2026_11_29_000004_create_employee_identity_outbox_table.php'))->up();
                User::forceCreate(['id' => 1, 'name' => 'Owner '.$key, 'email' => 'owner@'.$key.'.test', 'type' => 'admin', 'password' => Hash::make('owner-password')]);
                $this->hashes[$key] = Hash::make('current-password');
                User::forceCreate(['id' => 2, 'name' => 'Staff '.$key, 'email' => 'staff@'.$key.'.test', 'type' => 'employee', 'password' => $this->hashes[$key], 'phone' => '+970 599123456']);
                DB::table('employee_details')->insert(['id' => 1, 'user_id' => 2, 'is_suspended' => false, 'salary' => 2000, 'debts' => 100,
                    'number_of_work_hours' => 8, 'hour_work_price' => 20, 'overtime_work_price' => 30, 'start_work_time' => '09:00', 'weekly_days_off' => '["friday"]']);
            });
        }
        $this->staff = PlatformUser::create(['name' => 'Staff', 'email' => 'staff@a.test', 'password' => $this->hashes['a'], 'status' => 'active']);
        $this->staffMember = StoreMembership::create(['store_id' => $this->stores['a']->id, 'platform_user_id' => $this->staff->id, 'tenant_user_id' => 2, 'role' => 'employee', 'status' => 'active']);
        $this->staffToken = app(StoreTokenIssuer::class)->issue($this->staff, $this->staffMember);
    }

    private function change(string $path, array $body, ?string $id = null, bool $staff = false)
    {
        return $this->postJson('/api/'.$path, $body, ['Authorization' => 'Bearer '.($staff ? $this->staffToken : $this->tokens['a']), 'X-Operation-ID' => $id ?? (string) Str::uuid()]);
    }

    private function rows(string $table): int
    {
        return (int) $this->anchors['a']->query('SELECT COUNT(*) FROM '.$table)->fetchColumn();
    }

    private function newEmployee(): array
    {
        return ['name' => 'New employee', 'email' => 'new@a.test', 'password' => 'new-password', 'password_confirmation' => 'new-password', 'phone' => '+970 599222333', 'hour_work_price' => 20, 'overtime_work_price' => 30, 'number_of_work_hours' => '8', 'start_work_time' => '09:00', 'permissions' => [], 'weekly_days_off' => ['friday']];
    }

    private function login(string $email, string $password)
    {
        $this->flushHeaders();

        return $this->postJson('/api/platform/auth/login', ['email' => $email, 'password' => $password]);
    }

    public function test_create_links_only_the_new_employee_role_and_replay_never_creates_another_identity_or_mail(): void
    {
        $id = (string) Str::uuid();
        $body = $this->newEmployee();
        $this->change('create/employee', $body, $id)->assertJsonPath('status', 'success');
        $this->change('create/employee', $body, $id)->assertJsonPath('status', 'success');
        $central = PlatformUser::where('email', 'new@a.test')->sole();
        $local = $this->anchors['a']->query("SELECT password FROM users WHERE email='new@a.test'")->fetchColumn();
        $this->assertSame($local, $central->password);
        $this->assertTrue(Hash::check('new-password', $central->password));
        $this->assertFalse($central->is_super_admin);
        $this->assertSame('employee', StoreMembership::where('platform_user_id', $central->id)->sole()->role);
        $this->assertSame(1, $this->rows('employee_identity_outbox'));
        $this->assertStringNotContainsString('new-password', $this->anchors['a']->query('SELECT encrypted_plan FROM employee_identity_outbox')->fetchColumn());
        $this->login('new@a.test', 'new-password')->assertOk();
        Mail::assertNothingSent();
    }

    public function test_password_change_revokes_old_tokens_and_preserves_salary_and_the_other_store(): void
    {
        $this->change('employee/change-password', ['employee_id' => 1, 'password' => 'changed-password', 'password_confirmation' => 'changed-password'])->assertJsonPath('status', 'success');
        $this->postJson('/api/me', [], ['Authorization' => 'Bearer '.$this->staffToken])->assertUnauthorized();
        $this->login('staff@a.test', 'current-password')->assertUnauthorized();
        $this->login('staff@a.test', 'changed-password')->assertOk();
        $this->assertSame($this->staff->fresh()->password, $this->anchors['a']->query('SELECT password FROM users WHERE id=2')->fetchColumn());
        $this->assertSame($this->hashes['b'], $this->anchors['b']->query('SELECT password FROM users WHERE id=2')->fetchColumn());
        $this->assertSame(2000, (int) $this->anchors['a']->query('SELECT salary FROM employee_details WHERE id=1')->fetchColumn());
    }

    public function test_shared_or_privileged_central_account_cannot_be_reset_from_one_store(): void
    {
        StoreMembership::create(['store_id' => $this->stores['b']->id, 'platform_user_id' => $this->staff->id, 'tenant_user_id' => 2, 'role' => 'employee', 'status' => 'active']);
        $body = ['employee_id' => 1, 'password' => 'changed-password', 'password_confirmation' => 'changed-password'];
        $this->change('employee/change-password', $body)->assertStatus(409)->assertJsonPath('code', 'employee_account_identity_requires_review');
        $this->assertSame($this->hashes['a'], $this->anchors['a']->query('SELECT password FROM users WHERE id=2')->fetchColumn());
        $this->assertSame($this->hashes['a'], $this->staff->fresh()->password);
        $this->staff->update(['is_super_admin' => true]);
        $this->change('employee/change-password', $body)->assertStatus(409);
        $this->assertSame(0, $this->rows('employee_identity_outbox'));
    }

    public function test_central_failure_after_local_commit_is_recovered_by_the_same_operation_without_reapplying_local_changes(): void
    {
        DB::connection('platform')->unprepared("CREATE TRIGGER fail_identity BEFORE UPDATE ON platform_users BEGIN SELECT RAISE(ABORT,'synthetic-central-failure'); END");
        $id = (string) Str::uuid();
        $body = ['employee_id' => 1, 'password' => 'changed-password', 'password_confirmation' => 'changed-password'];
        $this->change('employee/change-password', $body, $id)->assertStatus(503)->assertDontSee('synthetic-central-failure');
        $local = $this->anchors['a']->query('SELECT password FROM users WHERE id=2')->fetchColumn();
        $this->assertTrue(Hash::check('changed-password', $local));
        $this->assertSame($this->hashes['a'], $this->staff->fresh()->password);
        DB::connection('platform')->unprepared('DROP TRIGGER fail_identity');
        $this->postJson('/api/me', [], ['Authorization' => 'Bearer '.$this->staffToken])->assertStatus(503)->assertJsonPath('code', 'employee_identity_sync_pending');
        $this->change('employee/change-password', $body, $id)->assertJsonPath('status', 'success');
        $this->assertSame($local, $this->anchors['a']->query('SELECT password FROM users WHERE id=2')->fetchColumn());
        $this->assertSame($local, $this->staff->fresh()->password);
        $this->assertSame(1, $this->rows('employee_operation_requests'));
    }

    public function test_employee_profile_failure_leaves_no_account_and_allows_retry(): void
    {
        $this->anchors['a']->exec("CREATE TRIGGER fail_employee_profile BEFORE INSERT ON employee_details BEGIN SELECT RAISE(ABORT,'synthetic-profile-failure'); END");
        $body = $this->newEmployee();
        $this->change('create/employee', $body)->assertJsonPath('status', 'error');
        $this->assertSame(2, $this->rows('users'));
        $this->assertSame(1, $this->rows('employee_details'));
        $this->assertSame(0, $this->rows('employee_identity_outbox'));
        $this->assertNull(PlatformUser::where('email', $body['email'])->first());

        $this->anchors['a']->exec('DROP TRIGGER fail_employee_profile');
        $this->change('create/employee', $body)->assertJsonPath('status', 'success');
        $this->assertSame(3, $this->rows('users'));
        $this->assertSame(2, $this->rows('employee_details'));
        $this->assertSame('17:00', $this->anchors['a']->query('SELECT end_work_time FROM employee_details WHERE id = 2')->fetchColumn());
        $this->assertSame(1, $this->rows('employee_identity_outbox'));
        $this->login($body['email'], $body['password'])->assertOk();
        Mail::assertNothingSent();
    }

    public function test_ledger_rollback_cannot_create_an_orphan_central_identity(): void
    {
        $this->anchors['a']->exec("CREATE TRIGGER fail_account BEFORE INSERT ON employee_operation_requests BEGIN SELECT RAISE(ABORT,'rollback'); END");
        $this->change('create/employee', $this->newEmployee())->assertStatus(500);
        $this->assertNull(PlatformUser::where('email', 'new@a.test')->first());
        $this->assertSame(2, $this->rows('users'));
        $this->assertSame(0, $this->rows('employee_identity_outbox'));
    }

    public function test_suspend_restore_and_delete_only_change_the_employee_membership_and_preserve_history(): void
    {
        $this->anchors['a']->exec("INSERT INTO employee_attendances(employee_id,date,worked_minutes) VALUES(1,'2026-11-23',480)");
        $this->change('suspend/employee', ['employee_id' => 1, 'reason' => 'Synthetic'])->assertJsonPath('status', 'success');
        $this->assertSame('suspended', $this->staffMember->fresh()->status);
        $this->change('restore/suspended/employee', ['employee_id' => 1])->assertJsonPath('status', 'success');
        $this->assertSame('active', $this->staffMember->fresh()->status);
        $this->assertSame($this->hashes['a'], $this->staff->fresh()->password);
        $this->change('delete/employee', ['employee_id' => 1])->assertJsonPath('status', 'success');
        $this->assertSame('revoked', $this->staffMember->fresh()->status);
        $this->assertSame(1, $this->rows('employee_attendances'));
        $this->assertSame('active', $this->memberships['a']->fresh()->status);
        $this->assertSame(0, (int) $this->anchors['b']->query('SELECT is_suspended FROM employee_details WHERE id=1')->fetchColumn());
    }

    public function test_ordinary_employee_and_email_collision_cannot_create_an_identity(): void
    {
        $this->change('create/employee', $this->newEmployee(), staff: true)->assertForbidden();
        $body = array_replace($this->newEmployee(), ['email' => $this->owner->email]);
        $this->change('create/employee', $body)->assertStatus(409);
        $this->assertSame(2, $this->rows('users'));
    }

    public function test_email_edit_preserves_password_and_moves_the_exclusive_employee_login(): void
    {
        $body = array_replace($this->newEmployee(), ['employee_id' => 1, 'name' => 'Renamed', 'email' => 'changed@a.test', 'phone' => '+970 599123456']);
        unset($body['password'], $body['password_confirmation']);
        $this->change('edit/employee', $body)->assertJsonPath('status', 'success');
        $this->assertSame('changed@a.test', $this->staff->fresh()->email);
        $this->assertSame($this->hashes['a'], $this->staff->fresh()->password);
        $this->login('staff@a.test', 'current-password')->assertUnauthorized();
        $this->login('changed@a.test', 'current-password')->assertOk();
    }

    public function test_crash_after_central_commit_reuses_its_audit_receipt_without_rotating_identity_twice(): void
    {
        $this->anchors['a']->exec("CREATE TRIGGER fail_applied BEFORE UPDATE ON employee_identity_outbox WHEN NEW.applied_at IS NOT NULL BEGIN SELECT RAISE(ABORT,'synthetic-mark-failure'); END");
        $id = (string) Str::uuid();
        $body = ['employee_id' => 1, 'password' => 'changed-password', 'password_confirmation' => 'changed-password'];
        $this->change('employee/change-password', $body, $id)->assertStatus(503);
        $version = $this->staff->fresh()->auth_version;
        $this->assertTrue(Hash::check('changed-password', $this->staff->fresh()->password));
        $this->anchors['a']->exec('DROP TRIGGER fail_applied');
        $this->change('employee/change-password', $body, $id)->assertJsonPath('status', 'success');
        $this->assertSame($version, $this->staff->fresh()->auth_version);
        $this->assertSame(1, PlatformAuditLog::where('action', 'identity.employee_synced')->count());
    }

    public function test_background_recovery_applies_pending_identity_and_refuses_an_unclaimed_database(): void
    {
        DB::connection('platform')->unprepared("CREATE TRIGGER fail_background BEFORE UPDATE ON platform_users BEGIN SELECT RAISE(ABORT,'synthetic'); END");
        $this->change('employee/change-password', ['employee_id' => 1, 'password' => 'changed-password', 'password_confirmation' => 'changed-password'])->assertStatus(503);
        DB::connection('platform')->unprepared('DROP TRIGGER fail_background');
        $applied = app(TenantExecution::class)->run($this->stores['a'], fn () => app(EmployeeAccountWorkspace::class)->applyPending());
        $this->assertSame(1, $applied);
        $this->login('staff@a.test', 'changed-password')->assertOk();
        $this->anchors['a']->exec('DELETE FROM _retail_platform_identity');
        $this->change('create/employee', $this->newEmployee())->assertStatus(409);
        $this->assertNull(PlatformUser::where('email', 'new@a.test')->first());
    }

    public function test_owner_cannot_restore_a_membership_revoked_or_changed_by_platform_control(): void
    {
        $this->staffMember->update(['status' => 'revoked']);
        $this->change('employee/change-password', ['employee_id' => 1, 'password' => 'changed-password', 'password_confirmation' => 'changed-password'])->assertStatus(409);
        $this->staffMember->update(['status' => 'active']);
        $this->change('suspend/employee', ['employee_id' => 1])->assertJsonPath('status', 'success');
        $this->staffMember->fresh()->forceFill(['auth_version' => (string) Str::uuid()])->save();
        $this->change('restore/suspended/employee', ['employee_id' => 1])->assertStatus(409);
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT is_suspended FROM employee_details WHERE id=1')->fetchColumn());
    }

    public function test_permission_delegation_preserves_original_grant_limits_and_checks_them_before_replay(): void
    {
        app(TenantExecution::class)->run($this->stores['a'], function () {
            User::forceCreate(['id' => 3, 'name' => 'Coworker', 'email' => 'coworker@a.test', 'type' => 'employee', 'password' => Hash::make('unused-password')]);
            DB::table('employee_details')->insert(['id' => 2, 'user_id' => 3, 'is_suspended' => false]);
            DB::table('permissions')->insert([['id' => 1, 'name' => 'Employees', 'name_en' => 'Employees View'], ['id' => 2, 'name' => 'Stock', 'name_en' => 'Stock'], ['id' => 3, 'name' => 'Payroll', 'name_en' => 'Employees Salary Pay']]);
            DB::table('employee_permissions')->insert([['employee_id' => 1, 'permission_id' => 1], ['employee_id' => 1, 'permission_id' => 2]]);
        });
        $actor = ['Authorization' => 'Bearer '.$this->staffToken];
        $this->getJson('/api/employees/2/permission-context', $actor)->assertForbidden();
        $owner = ['Authorization' => 'Bearer '.$this->tokens['a'], 'X-Operation-ID' => (string) Str::uuid()];
        $this->patchJson('/api/admin/employees/1/permission-delegation', ['can_delegate_permissions' => true], $owner)->assertJsonPath('status', 'success');
        $grant = $actor + ['X-Operation-ID' => (string) Str::uuid()];
        $this->patchJson('/api/employees/2/permissions', ['permission_ids' => [2]], $grant)->assertJsonPath('status', 'success');
        $count = $this->rows('employee_permission_audits');
        $this->patchJson('/api/employees/2/permissions', ['permission_ids' => [2]], $grant)->assertJsonPath('status', 'success');
        $this->assertSame($count, $this->rows('employee_permission_audits'));
        $this->patchJson('/api/employees/2/permissions', ['permission_ids' => [3]], $actor + ['X-Operation-ID' => (string) Str::uuid()])->assertForbidden();
        $this->patchJson('/api/employees/1/permissions', ['permission_ids' => []], $actor + ['X-Operation-ID' => (string) Str::uuid()])->assertForbidden();
        $owner['X-Operation-ID'] = (string) Str::uuid();
        $this->patchJson('/api/admin/employees/1/permission-delegation', ['can_delegate_permissions' => false], $owner)->assertJsonPath('status', 'success');
        $this->patchJson('/api/employees/2/permissions', ['permission_ids' => [2]], $grant)->assertForbidden();
    }
}
