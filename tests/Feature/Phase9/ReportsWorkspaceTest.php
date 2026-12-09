<?php

namespace Tests\Feature\Phase9;

use App\Models\User;
use App\Tenancy\Operations\TenantExecution;
use App\Tenancy\StoreTokenIssuer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EmployeeWorkspaceSchema;
use Tests\Support\Phase8StorefrontTestCase;

class ReportsWorkspaceTest extends Phase8StorefrontTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach ($this->stores as $key => $store) {
            EmployeeWorkspaceSchema::create($this->anchors[$key]);
            app(TenantExecution::class)->run($store, function () {
                (require database_path('migrations/2026_11_29_000002_create_employee_operation_requests_table.php'))->up();
                User::forceCreate(['id' => 1, 'name' => 'Synthetic owner', 'email' => 'owner@example.test', 'type' => 'admin', 'password' => 'unused']);
                DB::table('accounting_accounts')->insert([
                    ['id' => 1, 'code' => 'TEST-CASH', 'name_ar' => 'Synthetic asset', 'type' => 'asset', 'normal_balance' => 'debit', 'is_active' => true],
                    ['id' => 2, 'code' => 'TEST-EQUITY', 'name_ar' => 'Synthetic equity', 'type' => 'equity', 'normal_balance' => 'credit', 'is_active' => true],
                ]);
            });
        }
    }

    private function operation(string $path, array $body = [], ?string $id = null, string $method = 'POST', string $store = 'a')
    {
        $this->flushHeaders();

        return $this->json($method, '/api/'.$path, $body, ['Authorization' => 'Bearer '.$this->tokens[$store],
            'X-Store-ID' => $this->stores[$store]->id, 'X-Operation-ID' => $id ?? (string) Str::uuid()]);
    }

    public function test_home_badges_and_store_dashboard_read_only_the_selected_shop(): void
    {
        app(TenantExecution::class)->run($this->stores['a'], function () {
            DB::table('maintenance')->insert(['id'=>1,'status'=>'new']);
            DB::table('maintenance')->insert(['id'=>2,'status'=>'delivered']);
        });
        $first = $this->operation('admin/home/page/data', [], '', 'GET')->assertOk()->assertJsonPath('status', 'success');
        $this->assertSame(1, $first->json('data.dashboard_badges.maintenance'));
        $this->operation('admin/home/page/data', [], '', 'GET', 'b')->assertOk()->assertJsonPath('data.dashboard_badges.maintenance', 0);
        foreach (['a','b'] as $shop) {
            $this->operation('online-store/dashboard', [], '', 'GET', $shop)->assertOk()->assertJsonStructure(['data'=>['listings','orders']]);
        }
        $this->operation('admin/home/page/data', [], '', 'POST')->assertStatus(503);
    }

    public function test_manual_journal_and_reversal_are_replay_safe_and_reports_stay_in_the_selected_store(): void
    {
        $key = (string) Str::uuid();
        $data = ['entry_date' => '2026-12-02', 'currency' => 'شيكل', 'description' => 'Synthetic balanced journal',
            'lines' => [['account_id' => 1, 'debit' => 150], ['account_id' => 2, 'credit' => 150]]];
        $first = $this->operation('admin/accounting/journal', $data, $key)->assertCreated()->assertJsonPath('status', 'success');
        $id = $first->json('data.id');
        $this->operation('admin/accounting/journal', $data, $key)->assertCreated()->assertJsonPath('data.id', $id);
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM accounting_journal_entries')->fetchColumn());
        $this->assertSame(2, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM accounting_journal_lines')->fetchColumn());
        $this->assertSame(0, (int) $this->anchors['b']->query('SELECT COUNT(*) FROM accounting_journal_entries')->fetchColumn());
        $filters = ['from_date' => '2026-12-01', 'to_date' => '2026-12-02', 'currency' => 'شيكل'];
        foreach (['trial-balance', 'income-statement', 'balance-sheet', 'cash-flow', 'aging', 'quality', 'reconciliation'] as $report) {
            $this->operation('admin/accounting/'.$report, $filters, '', 'GET')->assertJsonPath('status', 'success');
        }
        $this->operation('admin/accounting/general-ledger', [...$filters, 'account_id' => 1], '', 'GET')->assertJsonPath('status', 'success');
        foreach (['sales', 'sales-profit', 'sales-purchases-expenses', 'expenses', 'expenses-summary', 'income', 'account-statement/people'] as $report) {
            $this->operation('admin/accounting-reports/'.$report, $filters, '', 'GET')->assertJsonPath('status', 'success');
        }
        $this->operation('admin/accounting/journal', $filters, '', 'GET', 'b')->assertJsonPath('data.total', 0);
        $key = (string) Str::uuid();
        $reason = ['reason' => 'Synthetic reversal', 'entry_date' => '2026-12-02'];
        $this->operation('admin/accounting/journal/'.$id.'/reverse', $reason, $key)->assertJsonPath('status', 'success');
        $this->operation('admin/accounting/journal/'.$id.'/reverse', $reason, $key)->assertJsonPath('status', 'success');
        $this->assertSame(2, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM accounting_journal_entries')->fetchColumn());
        $this->assertSame(0.0, (float) $this->anchors['a']->query('SELECT SUM(debit-credit) FROM accounting_journal_lines')->fetchColumn());
    }

    public function test_employee_cannot_access_administrator_reports_or_create_journals(): void
    {
        app(TenantExecution::class)->run($this->stores['a'], function () {
            User::forceCreate(['id' => 2, 'name' => 'Synthetic employee', 'email' => 'employee@example.test', 'type' => 'employee', 'password' => 'unused']);
            DB::table('employee_details')->insert(['id' => 1, 'user_id' => 2, 'is_suspended' => false]);
        });
        $this->memberships['a']->update(['role' => 'employee', 'tenant_user_id' => 2]);
        $this->tokens['a'] = app(StoreTokenIssuer::class)->issue($this->owner, $this->memberships['a']);
        $this->operation('admin/accounting/accounts', [], '', 'GET')->assertForbidden();
        $this->operation('admin/home/page/data', [], '', 'GET')->assertForbidden();
        $this->operation('online-store/dashboard', [], '', 'GET')->assertForbidden();
        $this->operation('online-store/listings/1', ['is_featured' => true], null, 'PATCH')->assertForbidden();
        $this->operation('admin/accounting/journal')->assertForbidden();
        $this->operation('admin/accounting/periods/0/close')->assertStatus(503);
    }

    public function test_store_owner_can_save_a_draft_and_publish_it_in_the_selected_store(): void
    {
        $tenant = $this->anchors['a'];
        $tenant->exec("UPDATE online_store_listings SET status = 'draft' WHERE id = 1");
        $tenant->exec("INSERT INTO view_image_products (id, itemId, imageUrl) VALUES (1, 1, 'product.jpg')");

        $draft = ['name_translations' => ['ar' => 'اسم المنتج في المتجر']];
        $saveKey = (string) Str::uuid();
        $this->operation('online-store/listings/1', $draft, $saveKey, 'PATCH')->assertOk()
            ->assertJsonPath('data.status', 'draft')->assertJsonPath('data.display.name', $draft['name_translations']['ar']);
        $this->operation('online-store/listings/1', $draft, $saveKey, 'PATCH')->assertOk()
            ->assertHeader('X-Operation-ID', $saveKey);
        $this->operation('online-store/listings/1/media', ['items' => []], null, 'PUT')->assertOk();
        $this->operation('online-store/listings/1/transition', ['status' => 'ready'])->assertUnprocessable();
        $media = ['source_type' => 'view_image', 'source_id' => 1, 'is_main' => true, 'is_visible' => true];
        $this->operation('online-store/listings/1/media', ['items' => [$media]], null, 'PUT')->assertOk();
        $this->operation('online-store/categories/1/listings', ['items' => []], null, 'PUT')->assertOk();
        $this->operation('online-store/categories/1/listings', ['items' => [['listing_id' => 1, 'sort_order' => 0]]], null, 'PUT')->assertOk();
        $this->operation('online-store/listings/1/transition', ['status' => 'ready'])->assertOk()
            ->assertJsonPath('data.status', 'ready');
        $this->operation('online-store/listings/1/transition', ['status' => 'published'])->assertOk()
            ->assertJsonPath('data.status', 'published');
        $this->operation('online-store/listings/1', [], null, 'GET', 'b')->assertOk()
            ->assertJsonPath('data.display.name', 'Store B product');
        $this->operation('online-store/listings/1', [], null, 'DELETE')->assertStatus(503);
    }
}
