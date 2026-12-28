<?php

namespace Tests\Feature\Phase9;

use App\Models\Platform\PlatformUser;
use App\Models\Platform\StoreMembership;
use App\Models\User;
use App\Services\Platform\ExistingEmployeeIdentity;
use App\Tenancy\Operations\TenantExecution;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\EmployeeWorkspaceSchema;
use Tests\Support\Phase8StorefrontTestCase;

class EmployeeWorkspaceTest extends Phase8StorefrontTestCase
{
    protected array $passwords = [];

    protected function setUp(): void
    {
        parent::setUp();
        foreach ($this->stores as $key => $store) {
            EmployeeWorkspaceSchema::create($this->anchors[$key]);
            $statement = $this->anchors[$key]->prepare('INSERT INTO _retail_platform_identity VALUES(?,?)');
            $statement->execute([$store->id, 'synthetic-resource-'.$key]);
            app(TenantExecution::class)->run($store, function () use ($key) {
                User::forceCreate(['id' => 1, 'name' => 'Owner '.$key, 'email' => 'owner-'.$key.'@example.test', 'type' => 'admin', 'password' => Hash::make('owner-test-password'), 'is_blocked' => false]);
                $this->passwords[$key] = Hash::make('employee-'.$key.'-password');
                User::forceCreate(['id' => 2, 'name' => 'Employee '.$key, 'email' => 'staff-'.$key.'@example.test', 'type' => 'employee', 'password' => $this->passwords[$key], 'is_blocked' => false,
                    'ui_preferences' => ['admin_dashboard' => ['button_order_keys' => ['tasks-'.$key], 'hidden_button_keys' => []]]]);
                User::forceCreate(['id' => 3, 'name' => 'Other employee', 'email' => 'other-'.$key.'@example.test', 'type' => 'employee', 'password' => Hash::make('other-test-password'), 'is_blocked' => false]);
                DB::table('employee_details')->insert([
                    ['id' => 1, 'user_id' => 2, 'is_suspended' => false, 'salary' => $key === 'a' ? 2000 : 3000, 'debts' => 10, 'number_of_work_hours' => 8, 'hour_work_price' => 20, 'weekly_days_off' => '["friday"]', 'can_delegate_permissions' => false],
                    ['id' => 2, 'user_id' => 3, 'is_suspended' => false, 'salary' => 9999, 'debts' => 0, 'number_of_work_hours' => 8, 'hour_work_price' => 50, 'weekly_days_off' => '["friday"]', 'can_delegate_permissions' => false],
                ]);
                DB::table('permissions')->insert(['id' => 7, 'name' => 'Permission '.$key, 'name_en' => $key === 'a' ? 'Stock' : 'Sales']);
                DB::table('employee_permissions')->insert(['id' => 1, 'employee_id' => 1, 'permission_id' => 7]);
                DB::table('employee_points_logs')->insert(['employee_id' => 1, 'points' => $key === 'a' ? 11 : 22, 'operation_type' => 'add']);
                foreach ([[1, 1, false], [2, 2, false], [3, 1, true]] as [$taskId, $employeeId, $paused]) {
                    DB::table('employee_tasks')->insert(['id' => $taskId, 'employee_id' => $employeeId,
                        'name' => 'Task '.$key.' '.$taskId, 'status' => 'pending', 'is_canceled' => false,
                        'is_paused' => $paused, 'not_shown_for_employee' => false, 'task_recurrence' => 'noRepeat',
                        'start_time' => now(), 'end_time' => now()->addHour(), 'created_at' => now(), 'updated_at' => now()]);
                }
            });
        }
    }

    public function test_employee_view_is_bound_to_store_grant_and_revalidates_the_target(): void
    {
        $this->enroll('a');
        $this->enroll('b');
        $auth = fn ($token) => ['Authorization' => 'Bearer '.$token];
        $owner = $this->tokens['a'];
        $response = $this->postJson('/api/admin/impersonate-employee/1', [], $auth($owner))
            ->assertOk()->assertJsonPath('status', 'success')->assertJsonMissingPath('token');
        $suffix = '.view.'.$response->json('employee_view');
        $this->postJson('/api/me', [], $auth($owner.$suffix))->assertOk()->assertJsonPath('user.id', 2)
            ->assertJsonPath('user.type', 'employee');
        $this->postJson('/api/me', [], $auth($this->tokens['b'].$suffix))->assertForbidden();
        $this->postJson('/api/me', [], $auth($owner.$suffix.'0'))->assertForbidden();
        $this->postJson('/api/admin/impersonate-employee/1', [], $auth($owner.$suffix))->assertForbidden();
        $this->anchors['a']->exec('UPDATE employee_details SET is_suspended=1 WHERE id=1');
        $this->postJson('/api/me', [], $auth($owner.$suffix))->assertForbidden();
        $this->postJson('/api/me', [], $auth($owner))->assertOk()->assertJsonPath('user.type', 'admin');
    }

    private function enroll(string $key): void
    {
        app(ExistingEmployeeIdentity::class)->link($this->stores[$key]->id, 2, 'staff-'.$key.'@example.test', true);
    }

    private function loginEmployee(string $key): string
    {
        $this->flushHeaders();

        return $this->postJson('/api/platform/auth/login', ['email' => 'staff-'.$key.'@example.test', 'password' => 'employee-'.$key.'-password'])
            ->assertOk()->json('platform_token');
    }

    private function switchEmployee(string $key, string $central): string
    {
        $this->flushHeaders();

        return $this->postJson('/api/platform/stores/'.$this->stores[$key]->id.'/switch', [], ['Authorization' => 'Bearer '.$central])
            ->assertOk()->json('store_token');
    }

    public function test_preview_and_apply_preserve_existing_employee_credentials_and_local_permissions(): void
    {
        $before = $this->anchors['a']->query('SELECT * FROM users ORDER BY id')->fetchAll();
        $members = StoreMembership::count();
        $plan = app(ExistingEmployeeIdentity::class)->link($this->stores['a']->id, 2, 'staff-a@example.test');
        $this->assertFalse($plan['applied']);
        $this->assertSame($members, StoreMembership::count());
        $this->assertNull(PlatformUser::where('email', 'staff-a@example.test')->first());
        $this->enroll('a');
        $this->assertSame($members + 1, StoreMembership::count());
        $this->assertSame($this->passwords['a'], PlatformUser::where('email', 'staff-a@example.test')->sole()->password);
        $this->enroll('a');
        $this->assertSame($members + 1, StoreMembership::count());
        $this->assertSame($before, $this->anchors['a']->query('SELECT * FROM users ORDER BY id')->fetchAll());
        $central = $this->loginEmployee('a');
        $this->flushHeaders();
        $this->getJson('/api/platform/stores', ['Authorization' => 'Bearer '.$central])->assertOk()
            ->assertJsonCount(1, 'stores')->assertJsonPath('stores.0.role', 'employee');
        $token = $this->switchEmployee('a', $central);
        $this->flushHeaders();
        $this->postJson('/api/me', [], ['Authorization' => 'Bearer '.$token, 'X-Store-ID' => $this->stores['a']->id])->assertOk()
            ->assertJsonPath('status', 'success')->assertJsonPath('user.type', 'employee')->assertJsonPath('user.employee.id', 1)
            ->assertJsonPath('employee_permissions.0.permission_name_en', 'Stock');
    }

    public function test_signed_image_key_is_stable_within_minute_and_scoped_to_grant(): void
    {
        $this->travelTo(now()->startOfMinute());
        $context = app(\App\Tenancy\TenantContext::class);
        $media = app(\App\Services\Platform\EmployeePrivateMedia::class);
        $urls = [];
        try {
            foreach (['a', 'b'] as $key) {
                $grant = \App\Models\Platform\StoreAccessToken::findOrFail(substr(explode('.', $this->tokens[$key])[0], 4));
                $context->activate($this->stores[$key], $this->memberships[$key], $grant);
                $paper = response()->json(['paper_image' => 'public/Papers/sample.jpg', 'img' => ['public/Papers/sample.jpg']]);
                $media->rewrite($paper);
                $this->assertSame($media->url('Papers/sample.jpg'), $paper->getData(true)['paper_image']);
                $this->assertSame($paper->getData(true)['img'][0], $paper->getData(true)['paper_image']);
                $urls[$key] = $media->url('EmployeeImages/photo.jpg');
                $this->travel(5)->seconds();
                $this->assertSame($urls[$key], $media->url('EmployeeImages/photo.jpg'));
                $grant->expires_at = now()->addSeconds(10);
                $this->assertStringContainsString('/'.$grant->expires_at->timestamp.'/', $media->url('EmployeeImages/photo.jpg'));
                $context->clear();
            }
            $this->assertNotSame($urls['a'], $urls['b']);
        } finally {
            $context->clear();
            $this->travelBack();
        }
    }

    public function test_owner_bundle_matches_the_two_dashboard_reads_and_opens_one_tenant_connection(): void
    {
        $headers = ['Authorization' => 'Bearer '.$this->tokens['a'], 'X-Store-ID' => $this->stores['a']->id];
        $settings = $this->getJson('/api/app/settings', $headers)->assertOk()->assertJsonPath('status', 'success')->json();
        $preferences = $this->getJson('/api/admin/ui-preferences', $headers)->assertOk()->json();
        $opens = 0;
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\ConnectionEstablished::class, function ($event) use (&$opens) {
            if (str_starts_with($event->connection->getName(), 'tenant_')) {
                $opens++;
            }
        });
        $this->postJson('/api/me', [], $headers + ['X-Store-Bootstrap' => '1'])->assertOk()
            ->assertJsonPath('app_settings', $settings)->assertJsonPath('ui_preferences', $preferences);
        $this->assertSame(1, $opens);
    }

    public function test_combined_profile_respects_store_and_does_not_add_admin_preferences_to_employee(): void
    {
        $this->enroll('a');
        $token = $this->switchEmployee('a', $this->loginEmployee('a'));
        $this->flushHeaders();
        $headers = ['Authorization' => 'Bearer '.$token, 'X-Store-ID' => $this->stores['a']->id];
        $settings = $this->getJson('/api/app/settings', $headers)->assertOk()->assertJsonPath('status', 'success')->json();
        $this->postJson('/api/me', [], $headers)->assertOk()->assertJsonMissingPath('app_settings');
        $headers['X-Store-Bootstrap'] = '1';
        $this->postJson('/api/me', [], $headers)->assertOk()->assertJsonPath('app_settings', $settings)
            ->assertJsonMissingPath('ui_preferences');
        $this->postJson('/api/me', [], [...$headers, 'X-Store-ID' => $this->stores['b']->id])->assertForbidden();
    }

    public function test_home_and_preferences_use_the_logged_in_employee_and_selected_shop(): void
    {
        foreach (['a', 'b', 'a'] as $key) {
            $this->enroll($key);
            $token = $this->switchEmployee($key, $this->loginEmployee($key));
            $headers = ['Authorization' => 'Bearer '.$token, 'X-Store-ID' => $this->stores[$key]->id];
            $this->flushHeaders();
            $this->getJson('/api/employee/home/data', $headers)->assertOk()->assertJsonPath('status', 'success')
                ->assertJsonPath('employee_details.user.name', 'Employee '.$key)
                ->assertJsonPath('employee_details.salary', $key === 'a' ? 2000 : 3000)
                ->assertJsonPath('employee_details.points', $key === 'a' ? 11 : 22)
                ->assertJsonCount(1, 'employee_details.tasks')->assertJsonPath('employee_details.tasks.0.name', 'Task '.$key.' 1');
            $this->getJson('/api/admin/ui-preferences', $headers)->assertOk()->assertJsonPath('data.admin_dashboard.button_order_keys.0', 'tasks-'.$key);
            $this->getJson('/api/employee/home/data?employee_id=2', $headers)->assertForbidden()->assertJsonPath('code', 'employee_selector_forbidden');
            $other = $key === 'a' ? 'b' : 'a';
            $this->getJson('/api/employee/home/data', [...$headers, 'X-Store-ID' => $this->stores[$other]->id])->assertForbidden();
            $this->getJson('/api/online-store/sales-policy', $headers)->assertForbidden();
        }
    }

    public function test_home_payroll_uses_actual_attendance_and_the_issued_monthly_balance(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 28)->setTime(12, 0));
        app(TenantExecution::class)->run($this->stores['a'], function () {
            DB::table('employee_attendances')->insert([
                ['employee_id' => 1, 'date' => '2026-12-21', 'worked_minutes' => 480],
                ['employee_id' => 2, 'date' => '2026-12-21', 'worked_minutes' => 720],
            ]);
            DB::table('employee_salary_periods')->insert([
                'employee_id' => 1, 'salary_month' => '2026-12-01', 'gross_entitlement' => 200,
                'normal_salary' => 170, 'overtime_salary' => 20, 'bonuses' => 10,
                'advances_applied' => 25, 'total_paid' => 100, 'remaining' => 75, 'status' => 'partial',
                'calculation_snapshot' => '{}',
            ]);
        });
        $this->enroll('a');
        $token = $this->switchEmployee('a', $this->loginEmployee('a'));
        $headers = ['Authorization' => 'Bearer '.$token, 'X-Store-ID' => $this->stores['a']->id];

        $this->getJson('/api/employee/home/data?include_monthly_payroll=1', $headers)->assertOk()
            ->assertJsonPath('employee_details.monthly_payroll', [
                'month' => '2026-12', 'worked_minutes' => 480, 'gross_entitlement' => 200,
                'advances' => 25, 'paid' => 100, 'remaining' => 75, 'issued' => true,
                'breakdown' => [
                    'normal_salary' => 170, 'overtime_salary' => 20, 'bonuses' => 10,
                    'normal_hours' => null, 'overtime_hours' => null,
                    'approved_overtime_minutes' => null, 'excluded_overtime_minutes' => null,
                ],
            ]);
        $this->getJson('/api/employee/home/data?include_monthly_payroll=1&employee_id=2', $headers)
            ->assertForbidden();
    }

    public function test_conflicting_central_identity_is_not_overwritten_and_blocked_employee_is_not_enrolled(): void
    {
        $central = PlatformUser::create(['name' => 'Unrelated', 'email' => 'staff-a@example.test', 'password' => 'different-password', 'status' => 'active']);
        try {
            $this->enroll('a');
            $this->fail('Conflicting central identity was reused.');
        } catch (TenantAccessDenied $error) {
            $this->assertSame('central_employee_identity_requires_review', $error->getResponse()->getData(true)['code']);
        }
        $this->assertTrue(Hash::check('different-password', $central->fresh()->password));
        $this->anchors['b']->exec('UPDATE employee_details SET is_suspended=1 WHERE id=1');
        try {
            $this->enroll('b');
            $this->fail('Suspended employee was enrolled.');
        } catch (TenantAccessDenied $error) {
            $this->assertSame(409, $error->getResponse()->getStatusCode());
        }
        $this->assertNull(PlatformUser::where('email', 'staff-b@example.test')->first());
    }

    public function test_membership_revocation_and_local_suspension_stop_existing_employee_sessions(): void
    {
        $this->enroll('a');
        $token = $this->switchEmployee('a', $this->loginEmployee('a'));
        $headers = ['Authorization' => 'Bearer '.$token, 'X-Store-ID' => $this->stores['a']->id];
        $this->anchors['a']->exec('UPDATE employee_details SET is_suspended=1 WHERE id=1');
        $this->flushHeaders();
        $this->getJson('/api/employee/home/data', $headers)->assertForbidden()->assertJsonPath('code', 'tenant_user_unavailable');
        $this->anchors['a']->exec('UPDATE employee_details SET is_suspended=0 WHERE id=1');
        $central = PlatformUser::where('email', 'staff-a@example.test')->sole();
        StoreMembership::where('platform_user_id', $central->id)->where('store_id', $this->stores['a']->id)->firstOrFail()->update(['status' => 'suspended']);
        $this->getJson('/api/employee/home/data', $headers)->assertUnauthorized();
    }

    public function test_personal_dashboard_order_does_not_edit_another_employee_or_grant_permissions(): void
    {
        $this->enroll('a');
        $token = $this->switchEmployee('a', $this->loginEmployee('a'));
        $headers = ['Authorization' => 'Bearer '.$token, 'X-Store-ID' => $this->stores['a']->id];
        $this->flushHeaders();
        $this->putJson('/api/admin/ui-preferences', ['user_id' => 3, 'admin_dashboard' => ['button_order_keys' => ['own-order']]], $headers)
            ->assertOk()->assertJsonPath('data.admin_dashboard.button_order_keys.0', 'own-order');
        $this->assertNull($this->anchors['a']->query('SELECT ui_preferences FROM users WHERE id=3')->fetchColumn());
        $this->assertSame('Stock', $this->anchors['a']->query('SELECT name_en FROM permissions WHERE id=7')->fetchColumn());
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM employee_permissions')->fetchColumn());
        $this->postJson('/api/me', [], $headers)->assertOk()->assertJsonPath('employee_permissions.0.permission_name_en', 'Stock');
    }

    public function test_wrong_tenant_marker_and_admin_or_mismatched_email_never_create_an_employee_link(): void
    {
        foreach ([[1, 'owner-a@example.test'], [2, 'someone-else@example.test']] as [$id,$email]) {
            try {
                app(ExistingEmployeeIdentity::class)->link($this->stores['a']->id, $id, $email, true);
                $this->fail('Unrelated local identity was linked.');
            } catch (TenantAccessDenied $error) {
                $this->assertSame(409, $error->getResponse()->getStatusCode());
            }
        }
        $this->anchors['a']->exec("UPDATE _retail_platform_identity SET store_uuid='unrelated-store'");
        try {
            $this->enroll('a');
            $this->fail('Mismatched database identity was accepted.');
        } catch (TenantAccessDenied $error) {
            $this->assertSame('employee_link_database_identity_mismatch', $error->getResponse()->getData(true)['code']);
        }
        $this->assertNull(PlatformUser::where('email', 'staff-a@example.test')->first());
    }
}
