<?php

namespace Tests\Feature\Phase9;

use App\Models\User;
use App\Tenancy\Operations\TenantExecution;
use Illuminate\Support\Str;
use Tests\Support\EmployeeWorkspaceSchema;
use Tests\Support\Phase8StorefrontTestCase;

final class RestaurantWorkspaceTest extends Phase8StorefrontTestCase
{
    public function test_dining_lifecycle_preserves_totals_and_excludes_other_stores(): void
    {
        $store = $this->stores['a'];
        $protected = $this->stores['b'];
        config()->set([
            'platform.activity_preview_enabled' => true,
            'platform.activity_preview_store_ids' => [$store->id, $protected->id],
            'platform.activity_protected_store_ids' => [$protected->id],
        ]);
        foreach ($this->stores as $key => $tenant) {
            $tenant->update(['business_type' => 'restaurant']);
            EmployeeWorkspaceSchema::create($this->anchors[$key]);
            app(TenantExecution::class)->run($tenant, function (): void {
                User::forceCreate(['id' => 1, 'name' => 'Fixture owner', 'email' => 'owner@example.test',
                    'type' => 'admin', 'password' => 'unused']);
            });
        }
        $this->dining('menu', store: 'b')->assertForbidden();
        $this->dining('tables')->assertStatus(503);
        app(TenantExecution::class)->run($store, function (): void {
            $migration = require database_path('modules/restaurant/2026_12_31_120000_create_restaurant_workspace.php');
            $migration->up();
            $migration->up();
        });
        config()->set('platform.storefront_legacy_link_store_id', $store->id);
        $this->dining('tables')->assertForbidden();
        config()->set('platform.storefront_legacy_link_store_id', null);
        $protectedSchema = $this->anchors['b']->query('SELECT name FROM sqlite_master ORDER BY name')->fetchAll();

        $this->dining('tables')->assertOk()->assertJsonCount(12, 'tables');
        $this->dining('menu', ['name' => 'برغر دجاج', 'category' => 'وجبات',
            'station' => 'grill', 'price_minor' => 2600, 'cost_minor' => 1000,
            'large_minor' => 500, 'extra_minor' => 300, 'active' => true])->assertOk()->assertJsonPath('id', 1);
        $this->dining('reserve', ['table_id' => 1, 'reserved' => true])->assertOk();

        $item = ['item_id' => 1, 'quantity' => 1, 'large' => false, 'extra' => false,
            'note' => 'بدون بصل', 'unit_minor' => 2600];
        $draft = ['revision' => 0, 'channel' => 'table', 'table_id' => 1, 'items' => [$item]];
        $key = (string) Str::uuid();
        $this->dining('send', $draft, $key)->assertOk()->assertJsonPath('order.status', 'new');
        $this->dining('send', $draft, $key)->assertOk()->assertJsonPath('order.id', 1);
        $this->dining('send', $draft)->assertUnprocessable()->assertJsonValidationErrors('table');
        $this->dining('tables')->assertOk()->assertJsonPath('tables.0.order.id', 1)
            ->assertJsonPath('tables.0.reserved', 0);

        $edit = array_replace($draft, ['id' => 1, 'revision' => 1, 'items' => [
            array_replace($item, ['quantity' => 2]),
        ]]);
        $this->dining('send', $edit)->assertOk()->assertJsonPath('order.total_minor', 5200);
        $this->dining('send', $edit)->assertUnprocessable()->assertJsonValidationErrors('revision');
        $this->dining('transfer', ['id' => 1, 'revision' => 2, 'table_id' => 2])
            ->assertOk()->assertJsonPath('order.table_id', 2);
        $this->dining('kitchen')->assertOk()->assertJsonPath('orders.0.items.0.note', 'بدون بصل');
        $this->dining('advance', ['id' => 1, 'revision' => 3])->assertOk()->assertJsonPath('order.status', 'preparing');
        $this->dining('advance', ['id' => 1, 'revision' => 4])->assertOk()->assertJsonPath('order.status', 'ready');
        $this->dining('deliver', ['id' => 1, 'revision' => 5])->assertUnprocessable();
        $split = ['id' => 1, 'revision' => 5, 'split_size' => 3, 'method' => 'card', 'amount_minor' => 1733];
        $payment = (string) Str::uuid();
        $this->dining('pay', $split, $payment)->assertOk()->assertJsonPath('order.paid_minor', 1733);
        $this->dining('pay', $split, $payment)->assertOk()->assertJsonCount(1, 'order.payments');
        $this->dining('cancel', ['id' => 1, 'revision' => 6, 'reason' => 'خطأ في الطلب'])->assertUnprocessable();
        $this->dining('pay', array_replace($split, ['revision' => 6, 'method' => 'cash']))
            ->assertOk()->assertJsonPath('order.paid_minor', 3466);
        $this->dining('pay', array_replace($split, ['revision' => 7]))->assertUnprocessable();
        $this->dining('pay', array_replace($split, ['revision' => 7, 'amount_minor' => 1734]))
            ->assertOk()->assertJsonPath('order.paid_minor', 5200);
        $this->dining('deliver', ['id' => 1, 'revision' => 8])->assertOk()->assertJsonPath('order.status', 'delivered');
        $this->dining('tables')->assertOk()->assertJsonPath('tables.1.order', null);
        $this->dining('kitchen')->assertOk()->assertJsonCount(0, 'orders');

        $this->dining('send', array_replace($draft, ['channel' => 'takeaway', 'table_id' => null]))
            ->assertOk()->assertJsonPath('order.id', 2);
        $this->dining('cancel', ['id' => 2, 'revision' => 1, 'reason' => 'ألغي بناءً على طلب الزبون'])
            ->assertOk()->assertJsonPath('order.status', 'cancelled');
        $this->dining('report')->assertOk()->assertJsonPath('week.6.net_minor', 5200)
            ->assertJsonPath('profit_minor', 3200)->assertJsonPath('top.0.quantity', 2);
        $this->dining('kitchen', store: 'b')->assertForbidden();
        $this->assertSame($protectedSchema, $this->anchors['b']->query('SELECT name FROM sqlite_master ORDER BY name')->fetchAll());
        $this->assertSame(3, (int) $this->anchors['a']->query('SELECT count(*) FROM dining_payments')->fetchColumn());
    }

    private function dining(string $path, ?array $data = null, ?string $key = null, string $store = 'a')
    {
        $headers = ['Authorization' => 'Bearer '.$this->tokens[$store], 'X-Store-ID' => $this->stores[$store]->id];
        $url = '/api/restaurant/'.$path;

        return $data === null ? $this->getJson($url, $headers)
            : $this->postJson($url, $data, $headers + ['X-Operation-ID' => $key ?? (string) Str::uuid()]);
    }
}
