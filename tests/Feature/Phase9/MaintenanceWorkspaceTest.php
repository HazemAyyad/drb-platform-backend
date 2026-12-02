<?php

namespace Tests\Feature\Phase9;

use App\Models\Product;
use App\Models\User;
use App\Services\InventoryCostingService;
use App\Tenancy\Operations\TenantExecution;
use App\Tenancy\StoreTokenIssuer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\EmployeeWorkspaceSchema;
use Tests\Support\Phase8StorefrontTestCase;

class MaintenanceWorkspaceTest extends Phase8StorefrontTestCase
{
    private string $mediaRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mediaRoot = 'F:/retail-platform-build-cache/maintenance-media-tests/'.Str::uuid();
        config()->set('tenant_operations.files_root', $this->mediaRoot.'/files');
        config()->set('tenant_operations.backup_root', $this->mediaRoot.'/backups');
        foreach ($this->stores as $key => $store) {
            EmployeeWorkspaceSchema::create($this->anchors[$key]);
            app(TenantExecution::class)->run($store, function () {
                (require database_path('migrations/2026_11_29_000002_create_employee_operation_requests_table.php'))->up();
                User::forceCreate(['id' => 1, 'name' => 'Synthetic owner', 'email' => 'owner@example.test', 'type' => 'admin', 'password' => 'unused']);
                DB::table('customers')->insert(['id' => 1, 'name' => 'Synthetic customer']);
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
                if (! preg_match('~^F:/retail-platform-build-cache/maintenance-media-tests/[a-f0-9-]{36}$~D', $resolved) || is_link($this->mediaRoot)) {
                    throw new \LogicException('Unsafe maintenance fixture cleanup.');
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

    public function test_maintenance_reads_create_no_cashbox_and_delivery_deducts_stock_and_collects_cash_once(): void
    {
        $this->operation('maintenance/daily-box', [], '')->assertJsonPath('status', 'success');
        $this->assertSame(0, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM boxes')->fetchColumn());
        $this->operation('maintenance/daily-session/open', ['opening_balance' => 0])->assertJsonPath('status', 'success');
        $key = (string) Str::uuid();
        $new = ['customer_id' => 1, 'description' => 'Synthetic repair'];
        $id = $this->operation('add/maintenance', $new, $key)->assertJsonPath('status', 'success')->json('maintenance_id');
        $this->operation('add/maintenance', $new, $key)->assertJsonPath('maintenance_id', $id);
        $this->operation('maintenance/sync/products', ['maintenance_id' => $id, 'products' => [['product_id' => 1, 'quantity' => 2, 'unit_price' => 50]],
            'labor_cost' => 20])->assertJsonPath('status', 'success');
        $key = (string) Str::uuid();
        $this->operation('maintenance/payment', ['maintenance_id' => $id, 'amount' => 30], $key)->assertJsonPath('status', 'success');
        $this->operation('maintenance/payment', ['maintenance_id' => $id, 'amount' => 30], $key)->assertJsonPath('status', 'success');
        $key = (string) Str::uuid();
        $deliver = ['maintenance_id' => $id, 'payments' => [['method' => 'cash', 'amount' => 40]]];
        $this->operation('maintenance/deliver', $deliver, $key)->assertJsonPath('status', 'success');
        $this->operation('maintenance/deliver', $deliver, $key)->assertJsonPath('status', 'success');
        $this->assertSame(8, (int) $this->anchors['a']->query('SELECT stock FROM products WHERE id=1')->fetchColumn());
        $this->assertSame(70.0, (float) $this->anchors['a']->query('SELECT SUM(total) FROM boxes')->fetchColumn());
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM instant_sales')->fetchColumn());
        $this->assertSame(0, (int) $this->anchors['b']->query('SELECT COUNT(*) FROM maintenance')->fetchColumn());
        $this->assertSame(10, (int) $this->anchors['b']->query('SELECT stock FROM products WHERE id=1')->fetchColumn());
    }

    public function test_maintenance_service_media_stays_private(): void
    {
        $this->flushHeaders();
        $first = $this->call('POST', '/api/maintenance/services', ['name' => 'Synthetic service', 'price' => 20], [],
            ['media' => [UploadedFile::fake()->image('service.png', 4, 4)]], ['HTTP_ACCEPT' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens['a'], 'HTTP_X_OPERATION_ID' => (string) Str::uuid()])->assertJsonPath('status', 'success');
        $url = $first->json('service.media.0.url');
        $this->assertStringContainsString('/MaintenanceServiceMedia/', $url);
        $this->flushHeaders();
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->flushHeaders();
        $this->get($url, ['X-Store-ID' => $this->stores['b']->id])->assertForbidden();
    }

    public function test_employee_cannot_use_maintenance_without_original_permission(): void
    {
        app(TenantExecution::class)->run($this->stores['a'], function () {
            User::forceCreate(['id' => 2, 'name' => 'Synthetic employee', 'email' => 'employee@example.test', 'type' => 'employee', 'password' => 'unused']);
            DB::table('employee_details')->insert(['id' => 1, 'user_id' => 2, 'is_suspended' => false]);
        });
        $this->memberships['a']->update(['role' => 'employee', 'tenant_user_id' => 2]);
        $this->tokens['a'] = app(StoreTokenIssuer::class)->issue($this->owner, $this->memberships['a']);
        $this->operation('get/new/maintenances', [], '', 'GET')->assertForbidden();
        $this->operation('add/maintenance', ['customer_id' => 1])->assertForbidden();
    }
}
