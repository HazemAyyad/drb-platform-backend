<?php

namespace Tests\Feature\Phase9;

use App\Models\Platform\PlatformUser;
use App\Models\Platform\StoreMembership;
use App\Models\User;
use App\Services\Platform\SalesReadWorkspace;
use App\Tenancy\Operations\TenantExecution;
use App\Tenancy\StoreTokenIssuer;
use Illuminate\Support\Facades\DB;
use Tests\Support\EmployeeWorkspaceSchema;
use Tests\Support\Phase8StorefrontTestCase;

class SalesReadWorkspaceTest extends Phase8StorefrontTestCase
{
    private string $staffToken;

    protected function setUp(): void
    {
        parent::setUp();
        foreach ($this->stores as $key => $store) {
            EmployeeWorkspaceSchema::create($this->anchors[$key]);
            app(TenantExecution::class)->run($store, function () use ($key) {
                User::forceCreate(['id' => 1, 'name' => 'Owner '.$key, 'email' => 'owner-'.$key.'@example.test', 'type' => 'admin', 'password' => 'unused']);
                User::forceCreate(['id' => 2, 'name' => 'Staff '.$key, 'email' => 'staff-'.$key.'@example.test', 'type' => 'employee', 'password' => 'unused']);
                DB::table('employee_details')->insert(['id' => 1, 'user_id' => 2, 'is_suspended' => false]);
                DB::table('permissions')->insert(['id' => 1, 'name' => 'Sales', 'name_en' => 'Sales']);
                DB::table('profit_sales')->insert(['id' => 1, 'buyer_name' => 'Buyer '.$key, 'created_at' => now(), 'updated_at' => now()]);
            });
        }
        $user = PlatformUser::create(['name' => 'Staff', 'email' => 'synthetic@example.test', 'password' => 'unused', 'status' => 'active']);
        $member = StoreMembership::create(['store_id' => $this->stores['a']->id, 'platform_user_id' => $user->id, 'tenant_user_id' => 2, 'role' => 'employee', 'status' => 'active']);
        $this->staffToken = app(StoreTokenIssuer::class)->issue($user, $member);
    }

    public function test_sales_rows_and_admin_list_follow_the_selected_shop_and_reject_cross_shop_selectors(): void
    {
        foreach (['a', 'b'] as $key) {
            $this->getJson('/api/all/profit/sales', ['Authorization' => 'Bearer '.$this->tokens[$key]])
                ->assertOk()->assertJsonPath('status', 'success')->assertJsonPath('profit_sales.0.buyer_name', 'Buyer '.$key);
            $this->getJson('/api/admin/users', ['Authorization' => 'Bearer '.$this->tokens[$key]])
                ->assertOk()->assertJsonPath('status', 'success')->assertJsonPath('admins.0.name', 'Owner '.$key);
        }
        $this->getJson('/api/all/profit/sales', ['Authorization' => 'Bearer '.$this->tokens['a'], 'X-Store-ID' => $this->stores['b']->id])->assertForbidden();
    }

    public function test_employees_need_sales_permission_and_cannot_read_the_admin_list_or_write_sales(): void
    {
        $this->getJson('/api/all/profit/sales', ['Authorization' => 'Bearer '.$this->staffToken])->assertForbidden();
        $this->anchors['a']->exec('INSERT INTO employee_permissions(employee_id,permission_id) VALUES(1,1)');
        $this->getJson('/api/all/profit/sales', ['Authorization' => 'Bearer '.$this->staffToken])->assertJsonPath('profit_sales.0.buyer_name', 'Buyer a');
        $this->getJson('/api/admin/users', ['Authorization' => 'Bearer '.$this->staffToken])->assertForbidden();
        $this->postJson('/api/create/instant/sale', [], ['Authorization' => 'Bearer '.$this->tokens['a']])->assertStatus(503)->assertJsonPath('code', 'employee_operations_not_ready');
        foreach (SalesReadWorkspace::ROUTES as $route) {
            $this->assertStringStartsWith('GET ', $route);
        }
    }
}
