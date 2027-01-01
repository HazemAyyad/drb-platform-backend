<?php

namespace Tests\Feature\Phase9;

use App\Models\User;
use App\Tenancy\Operations\TenantExecution;
use Illuminate\Support\Str;
use Tests\Support\EmployeeWorkspaceSchema;
use Tests\Support\Phase8StorefrontTestCase;

final class SupermarketWorkspaceTest extends Phase8StorefrontTestCase
{
    public function test_sale_return_revision_and_register_reconcile_in_only_the_enabled_tenant(): void
    {
        $pilot = $this->stores['a'];
        $protected = $this->stores['b'];
        config()->set([
            'platform.activity_preview_enabled' => true,
            'platform.activity_preview_store_ids' => [$pilot->id, $protected->id],
            'platform.activity_protected_store_ids' => [$protected->id],
        ]);
        foreach ($this->stores as $key => $store) {
            $store->update(['business_type' => 'supermarket']);
            EmployeeWorkspaceSchema::create($this->anchors[$key]);
            app(TenantExecution::class)->run($store, function (): void {
                User::forceCreate(['id' => 1, 'name' => 'Fixture owner', 'email' => 'owner@example.test',
                    'type' => 'admin', 'password' => 'unused']);
            });
        }
        $this->market('overview', store: 'b')->assertForbidden()->assertJsonPath('code', 'supermarket_access_denied');
        $this->market('overview')->assertStatus(503)->assertJsonPath('code', 'supermarket_not_ready');
        config()->set('platform.storefront_legacy_link_store_id', $pilot->id);
        $this->market('overview')->assertForbidden();
        config()->set('platform.storefront_legacy_link_store_id', null);

        app(TenantExecution::class)->run($pilot, function (): void {
            $migration = require database_path('modules/supermarket/2026_12_31_100000_create_market_workspace.php');
            $migration->up();
            $migration->up();
            (require database_path('modules/supermarket/2026_12_31_130000_add_market_cost_snapshots.php'))->up();
        });
        $oldProduct = $this->anchors['a']->query('SELECT * FROM products WHERE id = 1')->fetch();
        $protectedSchema = $this->anchors['b']->query('SELECT name FROM sqlite_master ORDER BY name')->fetchAll();
        $this->market('open', ['opening_minor' => 10000])->assertOk()->assertJsonPath('shift_id', 1);
        $this->market('product', [
            'name' => 'حليب', 'barcode' => '7290001000011', 'category' => 'ألبان',
            'price_minor' => 1250, 'units_per_pack' => 12,
        ])->assertOk()->assertJsonPath('product.id', 1);
        $this->market('receive', ['product_id' => 1, 'quantity' => 1, 'unit' => 'pack', 'cost_minor' => 400])
            ->assertOk()->assertJsonPath('product.balance', 12);
        $draft = ['customer' => 'سارة', 'discount' => 20,
            'lines' => [['product_id' => 1, 'quantity' => 2, 'price_minor' => 1250]]];
        $this->market('hold', $draft)->assertOk()->assertJsonPath('hold_id', 1);
        $this->market('close', ['shift_id' => 1, 'counted_minor' => 10000, 'expected_minor' => 10000])->assertUnprocessable();
        $this->market('sale', array_replace($draft, [
            'hold_id' => 1, 'shift_id' => 1, 'payments' => ['cash' => 13000, 'card' => 0, 'credit' => 0],
            'lines' => [['product_id' => 1, 'quantity' => 13, 'price_minor' => 1250]],
        ]))->assertUnprocessable()->assertJsonValidationErrors('quantity');
        $sale = $draft + ['hold_id' => 1, 'shift_id' => 1, 'payments' => ['cash' => 800, 'card' => 700, 'credit' => 500]];
        $key = (string) Str::uuid();
        $this->market('sale', $sale, $key)->assertOk()->assertJsonPath('invoice.total_minor', 2000);
        $this->market('sale', array_reverse($sale, true), $key)->assertOk()->assertJsonPath('invoice.id', 1);
        $this->market('sale', array_replace($sale, ['discount' => 0]), $key)->assertConflict();
        $this->market('products')->assertOk()->assertJsonPath('products.0.balance', 10);

        $return = ['sale_id' => 1, 'revision' => 0, 'reason' => 'استرجاع وحدة',
            'lines' => [['line_id' => 1, 'quantity' => 1, 'unit_minor' => 1000, 'restock' => true]],
            'payments' => ['cash' => 500, 'card' => 0, 'credit' => 500]];
        $returnKey = (string) Str::uuid();
        $this->market('return', $return, $returnKey)->assertOk()->assertJsonPath('return_id', 1);
        $this->market('return', $return, $returnKey)->assertOk()->assertJsonPath('return_id', 1);
        $this->market('return', $return)->assertUnprocessable();
        $this->market('products')->assertOk()->assertJsonPath('products.0.balance', 11);

        $edit = array_replace($return, [
            'return_id' => 1, 'revision' => 1, 'reason' => 'الصنف تالف ولا يعود للمخزون',
            'lines' => [['line_id' => 1, 'quantity' => 1, 'unit_minor' => 700, 'restock' => false]],
            'payments' => ['cash' => 200, 'card' => 0, 'credit' => 500],
        ]);
        $this->market('return', $edit)->assertOk()->assertJsonPath('invoice.returns.0.revision', 2);
        $this->market('return', $edit)->assertUnprocessable();
        $this->market('products')->assertOk()->assertJsonPath('products.0.balance', 10);
        $this->market('overview')->assertOk()->assertJsonPath('shift.expected_minor', 10600);
        $this->market('report')->assertOk()->assertJsonPath('week.6.net_minor', 1300)
            ->assertJsonPath('profit_minor', 500)->assertJsonPath('top.0.quantity', 2);
        $this->market('close', ['shift_id' => 1, 'counted_minor' => 10500, 'expected_minor' => 10600])
            ->assertOk()->assertJsonPath('difference_minor', -100);
        $this->market('sale', $sale)->assertUnprocessable();
        $this->market('overview', store: 'b')->assertForbidden();

        $this->assertSame($oldProduct, $this->anchors['a']->query('SELECT * FROM products WHERE id = 1')->fetch());
        $this->assertSame($protectedSchema, $this->anchors['b']->query('SELECT name FROM sqlite_master ORDER BY name')->fetchAll());
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT count(*) FROM market_sales')->fetchColumn());
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT count(*) FROM market_return_revisions')->fetchColumn());

        $this->checkCashierPermissions($pilot);
    }

    private function checkCashierPermissions($store): void
    {
        $staff = \App\Models\Platform\PlatformUser::create([
            'name' => 'Fixture cashier', 'email' => 'cashier@example.test',
            'password' => 'fixture-password', 'status' => 'active',
        ]);
        $this->anchors['a']->exec("INSERT INTO users (id,name,email,type,is_blocked) VALUES (2,'Cashier','cashier@example.test','employee',0)");
        $this->anchors['a']->exec("INSERT INTO employee_details (id,user_id,is_suspended) VALUES (2,2,0)");
        $membership = \App\Models\Platform\StoreMembership::create([
            'platform_user_id' => $staff->id, 'store_id' => $store->id,
            'tenant_user_id' => 2, 'role' => 'employee', 'status' => 'active',
        ]);
        $token = app(\App\Tenancy\StoreTokenIssuer::class)->issue($staff, $membership);
        $headers = ['Authorization' => 'Bearer '.$token, 'X-Store-ID' => $store->id];
        $this->getJson('/api/supermarket/products', $headers)->assertForbidden()
            ->assertJsonPath('code', 'activity_sales_permission_required');
        $this->anchors['a']->exec("INSERT INTO permissions (id,name_en) VALUES (200,'Sales')");
        $this->anchors['a']->exec("INSERT INTO employee_permissions (id,employee_id,permission_id) VALUES (200,2,200)");
        $this->getJson('/api/supermarket/products', $headers)->assertOk()
            ->assertJsonMissingPath('products.0.cost_minor');
        $this->getJson('/api/supermarket/report', $headers)->assertForbidden()
            ->assertJsonPath('code', 'activity_manager_permission_required');
        $this->postJson('/api/supermarket/receive', [], $headers)->assertForbidden();
    }

    private function market(string $path, ?array $payload = null, ?string $operation = null, string $store = 'a')
    {
        $headers = ['Authorization' => 'Bearer '.$this->tokens[$store], 'X-Store-ID' => $this->stores[$store]->id];
        $uri = '/api/supermarket/'.$path;
        if ($payload === null) {
            return $this->getJson($uri, $headers);
        }

        return $this->postJson($uri, $payload, $headers + ['X-Operation-ID' => $operation ?? (string) Str::uuid()]);
    }
}
