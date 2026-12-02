<?php

namespace Tests\Feature\Phase9;

use App\Models\Product;
use App\Models\User;
use App\Services\InventoryCostingService;
use App\Tenancy\Operations\TenantExecution;
use Illuminate\Support\Str;
use Tests\Support\EmployeeWorkspaceSchema;
use Tests\Support\Phase8StorefrontTestCase;

class InventoryWorkspaceTest extends Phase8StorefrontTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach ($this->stores as $key => $store) {
            EmployeeWorkspaceSchema::create($this->anchors[$key]);
            app(TenantExecution::class)->run($store, function () {
                (require database_path('migrations/2026_11_29_000002_create_employee_operation_requests_table.php'))->up();
                User::forceCreate(['id' => 1, 'name' => 'Synthetic owner', 'email' => 'owner@example.test', 'type' => 'admin', 'password' => 'unused']);
                Product::withoutEvents(function () {
                    $product = Product::findOrFail(1);
                    $product->forceFill(['stock' => 0])->save();
                    app(InventoryCostingService::class)->addOwnedStock($product, 10, 28, 'شيكل', 'opening_stock', null);
                });
            });
        }
    }

    private function operation(string $path, array $body, string $key)
    {
        $this->flushHeaders();

        return $this->postJson('/api/'.$path, $body, ['Authorization' => 'Bearer '.$this->tokens['a'],
            'X-Store-ID' => $this->stores['a']->id, 'X-Operation-ID' => $key]);
    }

    public function test_count_adjustment_and_cost_revaluation_are_replay_safe_and_tenant_local(): void
    {
        $body = ['product_id' => 1, 'actual_quantity' => 12, 'unit_cost' => 30, 'currency' => 'شيكل', 'reason' => 'Synthetic count'];
        $key = (string) Str::uuid();
        $first = $this->operation('product/stock/adjust', $body, $key)->assertOk()->assertJsonPath('status', 'success');
        $this->assertSame(340.0, (float) $first->json('inventory.inventory_value'));
        $this->operation('product/stock/adjust', $body, $key)->assertJsonPath('status', 'success');
        $this->operation('product/stock/adjust', [...$body, 'actual_quantity' => 14], $key)->assertStatus(409);
        $this->assertSame(12, (int) $this->anchors['a']->query('SELECT stock FROM products WHERE id=1')->fetchColumn());
        $this->assertSame(10, (int) $this->anchors['b']->query('SELECT stock FROM products WHERE id=1')->fetchColumn());
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM inventory_adjustments')->fetchColumn());
        $key = (string) Str::uuid();
        $revalue = ['product_id' => 1, 'new_unit_cost' => 40, 'currency' => 'شيكل', 'reason' => 'Synthetic revaluation'];
        $first = $this->operation('product/inventory/revalue', $revalue, $key)->assertJsonPath('status', 'success');
        $this->assertSame(480.0, (float) $first->json('inventory.inventory_value'));
        $this->operation('product/inventory/revalue', $revalue, $key)->assertJsonPath('adjustment.id', $first->json('adjustment.id'));
        $this->assertSame(2, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM inventory_adjustments')->fetchColumn());
        $this->assertSame(12, (int) $this->anchors['a']->query('SELECT stock FROM products WHERE id=1')->fetchColumn());
        $this->assertSame(0, (int) $this->anchors['b']->query('SELECT COUNT(*) FROM inventory_adjustments')->fetchColumn());
        $this->operation('product/inventory/summary', ['product_id' => 1], '')->assertJsonPath('status', 'success');
    }
}
