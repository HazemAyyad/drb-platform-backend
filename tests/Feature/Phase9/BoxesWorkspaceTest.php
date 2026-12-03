<?php

namespace Tests\Feature\Phase9;

use App\Models\User;
use App\Tenancy\Operations\TenantExecution;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EmployeeWorkspaceSchema;
use Tests\Support\Phase8StorefrontTestCase;

class BoxesWorkspaceTest extends Phase8StorefrontTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach ($this->stores as $key => $store) {
            EmployeeWorkspaceSchema::create($this->anchors[$key]);
            app(TenantExecution::class)->run($store, function () {
                (require database_path('migrations/2026_11_29_000002_create_employee_operation_requests_table.php'))->up();
                User::forceCreate(['id' => 1, 'name' => 'Synthetic owner', 'email' => 'owner@example.test', 'type' => 'admin', 'password' => 'unused']);
                DB::table('boxes')->insert([
                    ['id' => 1, 'name' => 'Synthetic till', 'currency' => 'شيكل', 'total' => 0, 'is_shown' => true],
                    ['id' => 2, 'name' => 'Synthetic safe', 'currency' => 'شيكل', 'total' => 0, 'is_shown' => true],
                ]);
            });
        }
    }

    private function write(string $path, array $body, string $id, string $store = 'a')
    {
        $this->flushHeaders();

        return $this->postJson('/api/'.$path, $body, ['Authorization' => 'Bearer '.$this->tokens[$store],
            'X-Store-ID' => $this->stores[$store]->id, 'X-Operation-ID' => $id]);
    }

    public function test_box_report_is_buffered_pdf_read_without_an_operation_key(): void
    {
        $this->postJson('/api/box/logs/report', ['box_id' => 1, 'from_date' => '2026-11-01', 'to_date' => '2026-11-30'],
            ['Authorization' => 'Bearer '.$this->tokens['a'], 'X-Store-ID' => $this->stores['a']->id])
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame(0, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM employee_operation_requests')->fetchColumn());
    }

    public function test_cash_contribution_and_transfer_are_atomic_replay_safe_and_store_local(): void
    {
        $deposit = ['box_id' => 1, 'total' => 100, 'reason_code' => 'owner_contribution'];
        $key = (string) Str::uuid();
        $this->write('add/box/balance', $deposit, $key)->assertOk()->assertJsonPath('status', 'success');
        $this->write('add/box/balance', $deposit, $key)->assertOk()->assertJsonPath('status', 'success');
        $this->write('add/box/balance', [...$deposit, 'total' => 101], $key)->assertStatus(409);
        $transfer = ['from_box_id' => 1, 'to_box_id' => 2, 'total' => 30];
        $key = (string) Str::uuid();
        $this->write('transfer/box/balance', $transfer, $key)->assertJsonPath('status', 'success');
        $this->write('transfer/box/balance', $transfer, $key)->assertJsonPath('status', 'success');
        $this->assertSame([70.0, 30.0], array_map('floatval', $this->anchors['a']->query('SELECT total FROM boxes ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN)));
        $this->assertSame(0.0, (float) $this->anchors['b']->query('SELECT SUM(total) FROM boxes')->fetchColumn());
        $this->assertSame(2, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM box_logs')->fetchColumn());
        $this->write('transfer/box/balance', [...$transfer, 'total' => 999], (string) Str::uuid())->assertJsonPath('status', 'error');
        $this->assertSame(100.0, (float) $this->anchors['a']->query('SELECT SUM(total) FROM boxes')->fetchColumn());
        $this->write('delete/box', ['box_id' => 1], (string) Str::uuid())->assertJsonPath('status', 'error');
        $this->write('show/box', ['box_id' => 1], '')->assertJsonPath('status', 'success');
        $this->flushHeaders();
        $this->getJson('/api/get/shown/boxes', ['Authorization' => 'Bearer '.$this->tokens['a'],
            'X-Store-ID' => $this->stores['b']->id])->assertForbidden();
    }

    public function test_new_box_requires_zero_opening_and_receipt_prevents_duplicate_creation(): void
    {
        $body = ['name' => 'Synthetic new till', 'currency' => 'شيكل', 'total' => 0];
        $key = (string) Str::uuid();
        $this->write('add/box', $body, $key)->assertJsonPath('status', 'success');
        $this->write('add/box', $body, $key)->assertJsonPath('status', 'success');
        $this->write('add/box', [...$body, 'total' => 100], (string) Str::uuid())->assertJsonPath('status', 'error');
        $this->assertSame(3, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM boxes')->fetchColumn());
        $this->assertSame(0.0, (float) $this->anchors['a']->query('SELECT SUM(total) FROM boxes')->fetchColumn());
    }

    public function test_employee_permissions_and_visible_boxes_limit_both_sides_of_transfers(): void
    {
        app(TenantExecution::class)->run($this->stores['a'], function () {
            User::forceCreate(['id' => 2, 'name' => 'Synthetic cashier', 'email' => 'cashier@example.test', 'type' => 'employee', 'password' => 'unused']);
            DB::table('employee_details')->insert(['id' => 1, 'user_id' => 2, 'is_suspended' => false, 'salary' => 2000, 'debts' => 0,
                'number_of_work_hours' => 8, 'hour_work_price' => 20, 'weekly_days_off' => '["friday"]']);
            DB::table('permissions')->insert([['id' => 91, 'name_en' => 'Sales'], ['id' => 92, 'name_en' => 'Boxes Section']]);
            DB::table('employee_permissions')->insert(['employee_id' => 1, 'permission_id' => 91]);
            DB::table('employee_visible_boxes')->insert(['employee_id' => 1, 'box_id' => 1]);
        });
        $this->memberships['a']->update(['role' => 'employee', 'tenant_user_id' => 2]);
        $this->tokens['a'] = app(\App\Tenancy\StoreTokenIssuer::class)->issue($this->owner, $this->memberships['a']);
        $this->flushHeaders();
        $shown = $this->getJson('/api/get/shown/boxes', ['Authorization' => 'Bearer '.$this->tokens['a']])->assertOk()->assertJsonPath('status', 'success');
        $this->assertStringNotContainsString('Synthetic safe', $shown->getContent());
        $deposit = ['box_id' => 1, 'total' => 20, 'reason_code' => 'owner_contribution'];
        $this->write('add/box/balance', $deposit, (string) Str::uuid())->assertForbidden();
        $this->anchors['a']->exec('INSERT INTO employee_permissions(employee_id,permission_id) VALUES(1,92)');
        $this->write('add/box/balance', $deposit, (string) Str::uuid())->assertJsonPath('status', 'success');
        $this->write('add/box/balance', [...$deposit, 'box_id' => 2], (string) Str::uuid())->assertJsonPath('status', 'error');
        $this->write('transfer/box/balance', ['from_box_id' => 1, 'to_box_id' => 2, 'total' => 10], (string) Str::uuid())->assertJsonPath('status', 'error');
        $this->assertSame([20.0, 0.0], array_map('floatval', $this->anchors['a']->query('SELECT total FROM boxes ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN)));
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM box_logs')->fetchColumn());
    }
}
