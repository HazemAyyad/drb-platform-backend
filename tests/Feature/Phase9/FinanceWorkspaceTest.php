<?php

namespace Tests\Feature\Phase9;

use App\Models\Product;
use App\Models\User;
use App\Services\InventoryCostingService;
use App\Tenancy\Operations\TenantExecution;
use App\Tenancy\StoreTokenIssuer;
use App\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\EmployeeWorkspaceSchema;
use Tests\Support\Phase8StorefrontTestCase;

class FinanceWorkspaceTest extends Phase8StorefrontTestCase
{
    private string $mediaRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mediaRoot = 'F:/retail-platform-build-cache/finance-media-tests/'.Str::uuid();
        config()->set('tenant_operations.files_root', $this->mediaRoot.'/files');
        config()->set('tenant_operations.backup_root', $this->mediaRoot.'/backups');
        foreach ($this->stores as $key => $store) {
            EmployeeWorkspaceSchema::create($this->anchors[$key]);
            app(TenantExecution::class)->run($store, function () {
                (require database_path('migrations/2026_11_29_000002_create_employee_operation_requests_table.php'))->up();
                User::forceCreate(['id' => 1, 'name' => 'Synthetic owner', 'email' => 'owner@example.test', 'type' => 'admin', 'password' => 'unused']);
                DB::table('customers')->insert(['id' => 1, 'name' => 'Synthetic customer']);
                DB::table('boxes')->insert(['id' => 1, 'name' => 'Synthetic till', 'currency' => 'شيكل', 'total' => 1000, 'is_shown' => true]);
                Product::withoutEvents(function () {
                    $product = Product::findOrFail(1);
                    $product->forceFill(['stock' => 0])->save();
                    app(InventoryCostingService::class)->addOwnedStock($product, 10, 20, 'شيكل', 'opening_stock', null);
                });
            });
        }
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->mediaRoot) && is_dir($this->mediaRoot)) {
                $resolved = str_replace('\\', '/', realpath($this->mediaRoot));
                if (! preg_match('~^F:/retail-platform-build-cache/finance-media-tests/[a-f0-9-]{36}$~D', $resolved) || is_link($this->mediaRoot)) {
                    throw new \LogicException('Unsafe finance fixture cleanup.');
                }
                File::deleteDirectory($resolved);
            }
        } finally {
            parent::tearDown();
        }
    }

    private function operation(string $path, array $body = [], ?string $key = null, string $method = 'POST')
    {
        $this->flushHeaders();

        return $this->json($method, '/api/'.$path, $body, ['Authorization' => 'Bearer '.$this->tokens['a'],
            'X-Store-ID' => $this->stores['a']->id, 'X-Operation-ID' => $key ?? (string) Str::uuid()]);
    }

    public function test_expense_asset_debt_and_destruction_replays_preserve_cash_and_inventory(): void
    {
        $key = (string) Str::uuid();
        $expense = ['name' => 'Synthetic expense', 'price' => 100, 'box_id' => 1];
        $this->operation('store/expense', $expense, $key)->assertJsonPath('status', 'success');
        $this->operation('store/expense', $expense, $key)->assertJsonPath('status', 'success');
        $id = (int) $this->anchors['a']->query('SELECT id FROM expenses LIMIT 1')->fetchColumn();
        $this->operation('edit/expense', ['name' => 'Synthetic edited expense', 'expense_id' => $id])->assertJsonPath('status', 'success');
        $this->assertSame(900.0, (float) $this->anchors['a']->query('SELECT total FROM boxes WHERE id=1')->fetchColumn());
        $key = (string) Str::uuid();
        $asset = ['name' => 'Synthetic asset', 'price' => 200, 'box_id' => 1, 'months_number' => 10];
        $this->operation('add/asset', $asset, $key)->assertJsonPath('status', 'success');
        $this->operation('add/asset', $asset, $key)->assertJsonPath('status', 'success');
        $key = (string) Str::uuid();
        $debt = ['customer_id' => 1, 'type' => 'given', 'amount' => 50, 'box_id' => 1, 'transaction_date' => '2026-12-02'];
        $this->operation('debt-ledger/transaction', $debt, $key)->assertJsonPath('status', 'success');
        $this->operation('debt-ledger/transaction', $debt, $key)->assertJsonPath('status', 'success');
        $this->assertSame(650.0, (float) $this->anchors['a']->query('SELECT total FROM boxes WHERE id=1')->fetchColumn());
        $key = (string) Str::uuid();
        $destruction = ['product_id' => 1, 'pieces_number' => 2, 'destruction_reason' => 'Synthetic damage'];
        $this->operation('store/destruction', $destruction, $key)->assertJsonPath('status', 'success');
        $this->operation('store/destruction', $destruction, $key)->assertJsonPath('status', 'success');
        $this->assertSame(8, (int) $this->anchors['a']->query('SELECT stock FROM products WHERE id=1')->fetchColumn());
        $this->assertSame(650.0, (float) $this->anchors['a']->query('SELECT total FROM boxes WHERE id=1')->fetchColumn());
        $this->assertSame(1000.0, (float) $this->anchors['b']->query('SELECT total FROM boxes WHERE id=1')->fetchColumn());
        $this->assertSame(10, (int) $this->anchors['b']->query('SELECT stock FROM products WHERE id=1')->fetchColumn());
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM assets')->fetchColumn());
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM destructions')->fetchColumn());
        $this->operation('debt-ledger/person', ['customer_id' => 1], '', 'GET')->assertJsonPath('status', 'success');
        $this->operation('expenses/report/export/csv', [], '', 'GET')->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $this->operation('expenses/report/export/xlsx', [], '', 'GET')->assertOk()->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    }

    public function test_official_picture_is_readable_only_in_its_selected_store(): void
    {
        $this->flushHeaders();
        $this->call('POST', '/api/store/picture', ['name' => 'Synthetic paper picture', 'description' => 'Synthetic evidence'], [],
            ['file' => UploadedFile::fake()->image('paper.png', 4, 4)], ['HTTP_ACCEPT' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens['a'], 'HTTP_X_OPERATION_ID' => (string) Str::uuid()])->assertJsonPath('status', 'success');
        $id = (int) $this->anchors['a']->query('SELECT id FROM pictures LIMIT 1')->fetchColumn();
        $url = $this->operation('show/picture', ['picture_id' => $id], '')->assertJsonPath('status', 'success')->json('picture.file');
        $this->assertStringContainsString('/Pictures/', $url);
        $this->flushHeaders();
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->flushHeaders();
        $this->get($url, ['X-Store-ID' => $this->stores['b']->id])->assertForbidden();
    }

    public function test_view_permission_does_not_grant_financial_creation_or_other_sections(): void
    {
        app(TenantExecution::class)->run($this->stores['a'], function () {
            User::forceCreate(['id' => 2, 'name' => 'Synthetic employee', 'email' => 'employee@example.test', 'type' => 'employee', 'password' => 'unused']);
            DB::table('employee_details')->insert(['id' => 1, 'user_id' => 2, 'is_suspended' => false]);
            DB::table('permissions')->insert(['id' => 91, 'name_en' => 'Financial Expenses View']);
            DB::table('employee_permissions')->insert(['employee_id' => 1, 'permission_id' => 91]);
        });
        $this->memberships['a']->update(['role' => 'employee', 'tenant_user_id' => 2]);
        $this->tokens['a'] = app(StoreTokenIssuer::class)->issue($this->owner, $this->memberships['a']);
        $this->operation('get/all/expenses', [], '', 'GET')->assertJsonPath('status', 'success');
        $this->operation('store/expense', ['name' => 'Forbidden', 'price' => 100, 'box_id' => 1])->assertForbidden();
        $this->operation('debt-ledger/summary', [], '', 'GET')->assertForbidden();
        $this->operation('get/all/assets', [], '', 'GET')->assertForbidden();
    }

    public function test_shared_statement_capability_works_only_in_its_store_and_expires(): void
    {
        $this->operation('debt-ledger/transaction', ['customer_id' => 1, 'type' => 'given', 'amount' => 50,
            'box_id' => 1, 'transaction_date' => '2026-12-02'])->assertJsonPath('status', 'success');
        $url = $this->operation('debt-ledger/person/share-link', ['customer_id' => 1, 'currency' => 'شيكل'])
            ->assertJsonPath('status', 'success')->json('share_url');
        $this->assertStringContainsString('/s/'.$this->stores['a']->slug.'/debt-statement/', $url);
        $console = new \ReflectionProperty($this->app, 'isRunningInConsole');
        $console->setValue($this->app, false);
        try {
        $this->flushHeaders();
        $this->get($url)->assertOk()->assertSee('Synthetic customer')->assertSee($this->stores['a']->name)
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->get(str_replace('/'.$this->stores['a']->slug.'/', '/'.$this->stores['b']->slug.'/', $url))->assertNotFound();
        \App\Models\Platform\Subscription::where('store_id', $this->stores['a']->id)->update(['ends_at' => now()->addYear()->toDateString()]);
        $this->travel(91)->days();
        $this->get($url)->assertNotFound();
        $this->assertFalse(app(TenantContext::class)->active());
        } finally {
            $console->setValue($this->app, true);
        }
    }
}
