<?php

namespace Tests\Feature\Phase9;

use App\Models\User;
use App\Tenancy\Operations\TenantExecution;
use App\Tenancy\StoreTokenIssuer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EmployeeWorkspaceSchema;
use Tests\Support\Phase8StorefrontTestCase;

class BusinessWorkspaceTest extends Phase8StorefrontTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach ($this->stores as $key => $store) {
            EmployeeWorkspaceSchema::create($this->anchors[$key]);
            app(TenantExecution::class)->run($store, function () {
                (require database_path('migrations/2026_11_29_000002_create_employee_operation_requests_table.php'))->up();
                User::forceCreate(['id' => 1, 'name' => 'Synthetic owner', 'email' => 'owner@example.test', 'type' => 'admin', 'password' => 'unused']);
                DB::table('customers')->insert(['id' => 1, 'name' => 'Synthetic customer']);
                DB::table('boxes')->insert(['id' => 1, 'name' => 'Synthetic till', 'currency' => 'شيكل', 'total' => 1000, 'is_shown' => true]);
            });
        }
    }

    private function operation(string $path, array $body = [], ?string $key = null, string $method = 'POST')
    {
        $this->flushHeaders();

        return $this->json($method, '/api/'.$path, $body, ['Authorization' => 'Bearer '.$this->tokens['a'],
            'X-Store-ID' => $this->stores['a']->id, 'X-Operation-ID' => $key ?? (string) Str::uuid()]);
    }

    public function test_project_expense_goal_and_followup_requests_are_tenant_local_and_replay_safe(): void
    {
        $key = (string) Str::uuid();
        $project = ['name' => 'Synthetic project', 'project_cost' => 500, 'products' => [['product_id' => 1]]];
        $this->operation('create/project', $project, $key)->assertJsonPath('status', 'success');
        $this->operation('create/project', $project, $key)->assertJsonPath('status', 'success');
        $projectId = (int) $this->anchors['a']->query('SELECT id FROM projects LIMIT 1')->fetchColumn();
        $key = (string) Str::uuid();
        $expense = ['project_id' => $projectId, 'box_id' => 1, 'expenses' => 75];
        $this->operation('add/project/expense', $expense, $key)->assertJsonPath('status', 'success');
        $this->operation('add/project/expense', $expense, $key)->assertJsonPath('status', 'success');
        $this->assertSame(925.0, (float) $this->anchors['a']->query('SELECT total FROM boxes WHERE id=1')->fetchColumn());
        $this->operation('get/project/expenses', ['project_id' => $projectId], '')->assertJsonPath('status', 'success');
        $key = (string) Str::uuid();
        $goal = ['name' => 'Synthetic target', 'type' => 'total_sell_values', 'targeted_value' => 1000,
            'start_date' => '2026-12-02', 'due_date' => '2026-12-02'];
        $first = $this->operation('add/goal', $goal, $key)->assertJsonPath('status', 'success');
        $this->operation('add/goal', $goal, $key)->assertJsonPath('goal.id', $first->json('goal.id'));
        $this->operation('show/goal', ['goal_id' => $first->json('goal.id')], '')->assertJsonPath('status', 'success');
        $key = (string) Str::uuid();
        $followup = ['customer_id' => 1, 'product_id' => 'Synthetic product note', 'admin_only' => 1];
        $this->operation('add/followup', $followup, $key)->assertJsonPath('status', 'success');
        $this->operation('add/followup', $followup, $key)->assertJsonPath('status', 'success');
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM projects')->fetchColumn());
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM goals')->fetchColumn());
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM followups')->fetchColumn());
        $this->assertSame(0, (int) $this->anchors['b']->query('SELECT COUNT(*) FROM projects')->fetchColumn());
        $this->assertSame(1000.0, (float) $this->anchors['b']->query('SELECT total FROM boxes WHERE id=1')->fetchColumn());
    }

    public function test_employee_cannot_read_private_followups_or_use_ungranted_business_permissions(): void
    {
        $this->operation('add/followup', ['customer_id' => 1, 'product_id' => 'Private', 'admin_only' => 1])->assertJsonPath('status', 'success');
        $id = (int) $this->anchors['a']->query('SELECT id FROM followups LIMIT 1')->fetchColumn();
        app(TenantExecution::class)->run($this->stores['a'], function () {
            User::forceCreate(['id' => 2, 'name' => 'Synthetic employee', 'email' => 'employee@example.test', 'type' => 'employee', 'password' => 'unused']);
            DB::table('employee_details')->insert(['id' => 1, 'user_id' => 2, 'is_suspended' => false]);
            DB::table('permissions')->insert(['id' => 91, 'name_en' => 'Follow-up Section']);
            DB::table('employee_permissions')->insert(['employee_id' => 1, 'permission_id' => 91]);
        });
        $this->memberships['a']->update(['role' => 'employee', 'tenant_user_id' => 2]);
        $this->tokens['a'] = app(StoreTokenIssuer::class)->issue($this->owner, $this->memberships['a']);
        $this->operation('show/followup', ['followup_id' => $id], '')->assertJsonPath('status', 'error');
        $this->operation('create/project', ['name' => 'Forbidden', 'project_cost' => 0])->assertForbidden();
        $this->operation('add/goal', ['name' => 'Forbidden'])->assertForbidden();
    }
}
