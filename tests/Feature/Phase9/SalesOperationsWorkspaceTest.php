<?php

namespace Tests\Feature\Phase9;

use App\Models\Product;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\InventoryCostingService;
use App\Tenancy\Operations\TenantExecution;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Http\UploadedFile;
use Tests\Support\EmployeeWorkspaceSchema;
use Tests\Support\Phase8StorefrontTestCase;

class SalesOperationsWorkspaceTest extends Phase8StorefrontTestCase
{
    public function test_imported_carrier_parcels_cannot_trigger_legacy_provider_requests(): void
    {
        \Illuminate\Support\Facades\Http::fake();
        $carrier = app(\App\Services\ShiplyService::class);
        foreach ([
            fn () => $carrier->cancelParcel('legacy-original-parcel', 'live'),
            fn () => $carrier->getParcel('legacy-original-parcel', 'live'),
            fn () => $carrier->getParcelPdf('legacy-original-parcel', 'live'),
            fn () => $carrier->getParcelPdfV2('legacy-original-parcel', mode: 'live'),
            fn () => (new \ReflectionMethod($carrier, 'request'))->invoke($carrier, 'GET', '/parcels/assignQRCode/legacy-original-parcel', [], 'live'),
            fn () => (new \ReflectionMethod($carrier, 'request'))->invoke($carrier, 'POST', '/parcels/create', [], 'live'),
            fn () => (new \ReflectionMethod($carrier, 'requestMultipart'))->invoke($carrier, '/parcel-content/create', [], [], 'live'),
        ] as $operation) {
            try {
                $operation();
                $this->fail('An unmanaged parcel operation reached the legacy provider.');
            } catch (\App\Tenancy\TenantAccessDenied $error) {
                $this->assertSame('shiply_store_context_required', $error->getResponse()->getData(true)['code']);
                $this->assertSame(503, $error->getResponse()->getStatusCode());
            }
        }
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach ($this->stores as $key => $store) {
            EmployeeWorkspaceSchema::create($this->anchors[$key]);
            app(TenantExecution::class)->run($store, function () {
                (require database_path('migrations/2026_11_29_000002_create_employee_operation_requests_table.php'))->up();
                User::forceCreate(['id' => 1, 'name' => 'Synthetic owner', 'email' => 'owner@example.test', 'type' => 'admin', 'password' => 'unused']);
                AppSetting::set(AppSetting::KEY_AUTO_SYNC_META_CATALOG, '1');
                $product = Product::withoutEvents(function () {
                    $product = Product::findOrFail(1);
                    $product->forceFill(['stock' => 0, 'is_sale_blocked' => false])->save();

                    return $product;
                });
                Product::withoutEvents(fn () => app(InventoryCostingService::class)->addOwnedStock($product, 10, 28, 'شيكل', 'opening_stock', null));
            });
        }
    }

    private function write(string $path, array $body, string $key, string $store = 'a')
    {
        return $this->postJson('/api/'.$path, $body, ['Authorization' => 'Bearer '.$this->tokens[$store], 'X-Operation-ID' => $key]);
    }

    private function rows(string $table, string $store = 'a'): array
    {
        return $this->anchors[$store]->query('SELECT * FROM '.$table.' ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
    }

    public function test_sentence_suggestions_confirm_dictionary_names_in_the_selected_store_without_creating_sales(): void
    {
        foreach ($this->stores as $store) {
            app(TenantExecution::class)->run($store, function () {
                if (! \Illuminate\Support\Facades\Schema::hasTable('product_alias_mappings')) {
                    (require database_path('migrations/2026_07_14_000001_create_product_alias_mappings_table.php'))->up();
                }
                DB::table('products')->insert([
                    ['id' => 100, 'nameAr' => 'تيوب 26', 'product_code' => 'TUBE-26', 'stock' => 10, 'is_sale_blocked' => false],
                    ['id' => 101, 'nameAr' => 'تيوب 126', 'product_code' => 'TUBE-126', 'stock' => 8, 'is_sale_blocked' => false],
                    ['id' => 102, 'nameAr' => 'فرامل خلفية هيدروليك', 'product_code' => 'REAR-H', 'stock' => 2, 'is_sale_blocked' => false],
                    ['id' => 103, 'nameAr' => 'فرامل خلفية ميكانيك', 'product_code' => 'REAR-M', 'stock' => 4, 'is_sale_blocked' => false],
                    ['id' => 104, 'nameAr' => 'شاحن 84 فولت', 'product_code' => 'CH-84', 'stock' => 4, 'is_sale_blocked' => false],
                    ['id' => 105, 'nameAr' => 'بطارية 84 فولت', 'product_code' => 'BAT-84', 'stock' => 4, 'is_sale_blocked' => false],
                ]);
            });
        }

        $text = ['text' => 'حط داخليتين ٢٦ وبريك خلفي، الدفع كاش'];
        $suggestions = $this->write('products/paste-suggestions', $text, (string) Str::uuid())->assertOk()
            ->assertJsonCount(2, 'lines')->assertJsonPath('lines.0.quantity', 2)
            ->assertJsonPath('lines.0.suggestions.0.product.id', 100)
            ->assertJsonCount(1, 'lines.0.suggestions')
            ->assertJsonCount(2, 'lines.1.suggestions');
        $this->assertSame('بريك خلفي', $suggestions->json('lines.1.search_text'));
        config(['services.sales_sentence_ai.api_key' => 'test-key']);
        \Illuminate\Support\Facades\Http::fake([
            'api.groq.com/*' => \Illuminate\Support\Facades\Http::response(['choices' => [['message' => ['content' => json_encode([
                'items' => [
                    ['original' => 'شاحنين', 'query' => 'شاحن', 'quantity' => 2],
                    ['original' => '84 فولت', 'query' => '84 فولت', 'quantity' => 1],
                ],
            ])]]]]),
        ]);
        $this->write('products/paste-suggestions', ['text' => 'شاحنين، 84 فولت', 'use_ai' => true], (string) Str::uuid())->assertOk()
            ->assertJsonCount(1, 'lines')->assertJsonPath('lines.0.quantity', 2)
            ->assertJsonPath('lines.0.search_text', 'شاحن 84 فولت')->assertJsonCount(1, 'lines.0.suggestions');
        $this->write('products/paste-suggestions', ['text' => 'حط شاحنين 84 فولت'], (string) Str::uuid())->assertOk()
            ->assertJsonPath('lines.0.quantity', 2)->assertJsonCount(1, 'lines.0.suggestions')
            ->assertJsonPath('lines.0.suggestions.0.product.id', 104);
        $this->write('products/paste-suggestions', ['text' => 'عدد 0 تيوب'], (string) Str::uuid())->assertUnprocessable();
        $key = (string) Str::uuid();
        $alias = ['alias_text' => 'تيوب الورشة', 'product_id' => 100];
        $this->write('products/paste-alias', $alias, $key)->assertOk();
        $this->write('products/paste-alias', $alias, $key)->assertOk();
        $this->assertSame(1, (int) $this->rows('product_alias_mappings')[0]['times_used']);
        $this->assertCount(0, $this->rows('product_alias_mappings', 'b'));
        $this->write('products/paste-suggestions', ['text' => 'تيوب الورشة'], (string) Str::uuid())->assertOk()
            ->assertJsonPath('lines.0.suggestions.0.product.id', 100);
        $this->write('products/paste-suggestions', ['text' => 'تيوب الورشة'], (string) Str::uuid(), 'b')->assertOk()
            ->assertJsonPath('lines.0.suggestions', []);
        $this->assertCount(0, $this->rows('instant_sales'));
        $this->assertCount(0, $this->rows('instant_sales', 'b'));
    }

    public function test_open_sale_retry_edit_and_cancel_preserve_stock_money_and_shop_isolation(): void
    {
        $key = (string) Str::uuid();
        $this->write('sales/daily-session/open', ['confirm_opening_variance' => true], $key)->assertJsonPath('status', 'success');
        $this->write('sales/daily-session/open', ['confirm_opening_variance' => true], $key)->assertJsonPath('status', 'success');
        $this->assertCount(1, $this->rows('sales_daily_sessions'));
        $body = ['product_id' => 1, 'quantity' => 2, 'cost' => 60, 'total_cost' => 120, 'discount' => 0, 'type' => 'normal', 'buyer_type' => 'unknown', 'payment_box_value' => 120];
        $saleKey = (string) Str::uuid();
        $sale = $this->write('create/instant/sale', $body, $saleKey)->assertJsonPath('status', 'success');
        $saleId = (int) $sale->json('instant_sale_id');
        $this->write('create/instant/sale', $body, $saleKey)->assertJsonPath('instant_sale_id', $saleId);
        $this->assertCount(1, $this->rows('instant_sales'));
        $this->assertSame(8, (int) $this->rows('products')[0]['stock']);
        $this->assertEquals(120, array_sum(array_column($this->rows('boxes'), 'total')), json_encode($this->rows('boxes')));
        $this->assertSame(10, (int) $this->rows('products', 'b')[0]['stock']);
        $this->assertCount(0, $this->rows('instant_sales', 'b'));
        $this->write('create/instant/sale', $body + ['notes' => 'changed request'], $saleKey)->assertStatus(409);
        $edit = $body; $edit['instant_sale_id'] = $saleId; $edit['quantity'] = 1; $edit['total_cost'] = 60; $edit['payment_box_value'] = 60;
        $editKey = (string) Str::uuid();
        $this->write('edit/instant/sale', $edit, $editKey)->assertJsonPath('status', 'success');
        $this->write('edit/instant/sale', $edit, $editKey)->assertJsonPath('status', 'success');
        $this->assertSame(9, (int) $this->rows('products')[0]['stock']);
        $this->assertEquals(60, array_sum(array_column($this->rows('boxes'), 'total')));
        $cancelKey = (string) Str::uuid();
        $this->write('cancel/instant/sale', ['instant_sale_id' => $saleId], $cancelKey)->assertJsonPath('status', 'success');
        $this->write('cancel/instant/sale', ['instant_sale_id' => $saleId], $cancelKey)->assertJsonPath('status', 'success');
        $this->assertSame(10, (int) $this->rows('products')[0]['stock']);
        $box = $this->rows('boxes')[0];
        $this->assertEquals(0, (float) $box['total']);
    }

    public function test_profit_sale_attachment_retry_is_private_and_cancellation_reverses_cash_once(): void
    {
        $this->write('sales/daily-session/open', ['confirm_opening_variance' => true], (string) Str::uuid())->assertJsonPath('status', 'success');
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a8xkAAAAASUVORK5CYII=');
        $key = (string) Str::uuid();
        foreach ([1, 2] as $attempt) {
            $this->post('/api/create/profit/sale', ['total_cost' => 50, 'payment_box_value' => 50, 'buyer_type' => 'unknown',
                'image' => UploadedFile::fake()->createWithContent('receipt.png', $png)],
                ['Accept' => 'application/json', 'Authorization' => 'Bearer '.$this->tokens['a'], 'X-Operation-ID' => $key])->assertJsonPath('status', 'success');
        }
        $sales = $this->rows('profit_sales');
        $this->assertCount(1, $sales);
        $this->assertEquals(50, (float) $this->rows('boxes')[0]['total']);
        $this->assertCount(0, $this->rows('profit_sales', 'b'));
        $detail = $this->getJson('/api/show/profit/sale?profit_sale_id='.$sales[0]['id'], ['Authorization' => 'Bearer '.$this->tokens['a']])
            ->assertJsonPath('status', 'success');
        $url = $detail->json('profit_sale_details.image_path');
        $this->assertStringContainsString('/profit-sale-media/', $url);
        $this->get($url)->assertOk();
        $this->get(str_replace($this->stores['a']->id, $this->stores['b']->id, $url))->assertNotFound();
        $cancel = (string) Str::uuid();
        $this->write('cancel/profit/sale', ['profit_sale_id' => $sales[0]['id']], $cancel)->assertJsonPath('status', 'success');
        $this->write('cancel/profit/sale', ['profit_sale_id' => $sales[0]['id']], $cancel)->assertJsonPath('status', 'success');
        $this->assertEquals(0, (float) $this->rows('boxes')[0]['total']);
    }

    public function test_order_confirmation_deducts_stock_once_and_cancel_releases_it_without_touching_the_other_shop(): void
    {
        $this->write('sales/daily-session/open', ['session_type' => 'sales_orders', 'confirm_opening_variance' => true], (string) Str::uuid())->assertJsonPath('status', 'success');
        $body = ['customer_name' => 'Synthetic order buyer', 'payment_type' => 'credit', 'reserve_stock' => true,
            'items' => [['product_id' => 1, 'quantity' => 2, 'unit_price' => 60]]];
        $nonce = (string) Str::uuid();
        $created = $this->write('sales/order', $body, $nonce)->assertJsonPath('status', 'success');
        $id = (int) $created->json('sales_order.id');
        $this->write('sales/order', $body, $nonce)->assertJsonPath('sales_order.id', $id);
        $this->assertCount(1, $this->rows('sales_orders'));
        $confirm = (string) Str::uuid();
        $this->write('sales/order/confirm', ['sales_order_id' => $id], $confirm)->assertJsonPath('status', 'success');
        $this->write('sales/order/confirm', ['sales_order_id' => $id], $confirm)->assertJsonPath('status', 'success');
        $this->assertSame(8, (int) $this->rows('products')[0]['stock']);
        $this->assertSame(10, (int) $this->rows('products', 'b')[0]['stock']);
        $this->assertCount(0, $this->rows('sales_orders', 'b'));
        $this->getJson('/api/sales/order?sales_order_id='.$id, ['Authorization' => 'Bearer '.$this->tokens['a'], 'X-Store-ID' => $this->stores['b']->id])->assertForbidden();
        $cancel = (string) Str::uuid();
        $this->write('sales/order/cancel', ['sales_order_id' => $id], $cancel)->assertJsonPath('status', 'success');
        $this->write('sales/order/cancel', ['sales_order_id' => $id], $cancel)->assertJsonPath('status', 'success');
        $this->assertSame(10, (int) $this->rows('products')[0]['stock']);
    }

    public function test_pickup_order_media_and_delivery_work_without_shiply_and_do_not_repeat_cash_or_stock(): void
    {
        app(TenantExecution::class)->run($this->stores['a'], fn () => DB::table('delivery_companies')->insert([
            'id' => 1, 'name' => 'Synthetic pickup', 'code' => 'pickup', 'delivery_type' => 'pickup', 'is_active' => true]));
        $this->write('sales/daily-session/open', ['session_type' => 'sales_orders', 'confirm_opening_variance' => true], (string) Str::uuid())->assertJsonPath('status', 'success');
        $created = $this->write('sales/order', ['customer_name' => 'Synthetic pickup buyer', 'customer_phone' => '0599000010', 'payment_type' => 'cash',
            'delivery_company_id' => 1, 'delivery_company_name' => 'Synthetic pickup',
            'items' => [['product_id' => 1, 'quantity' => 2, 'unit_price' => 60]]], (string) Str::uuid())->assertJsonPath('status', 'success');
        $id = (int) $created->json('sales_order.id');
        $this->write('sales/order/confirm', ['sales_order_id' => $id], (string) Str::uuid())->assertJsonPath('status', 'success');
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a8xkAAAAASUVORK5CYII=');
        foreach (['items_group', 'packaged', 'testing', 'document'] as $category) {
            $nonce = (string) Str::uuid();
            foreach ([1, 2] as $attempt) {
                $this->post('/api/sales/order/media', ['sales_order_id' => $id, 'category' => $category,
                    'media' => [UploadedFile::fake()->createWithContent('parcel.png', $png)]],
                    ['Accept' => 'application/json', 'Authorization' => 'Bearer '.$this->tokens['a'], 'X-Operation-ID' => $nonce])->assertJsonPath('status', 'success');
            }
        }
        $this->assertCount(4, $this->rows('sales_order_media'));
        $this->assertCount(0, $this->rows('sales_order_media', 'b'));
        $this->write('sales/order/ready', ['sales_order_id' => $id], (string) Str::uuid())->assertJsonPath('sales_order.status', 'ready');
        $this->write('sales/order/handover', ['sales_order_id' => $id, 'delivery_company_id' => 1], (string) Str::uuid())->assertJsonPath('status', 'success');
        $nonce = (string) Str::uuid();
        $this->write('sales/order/deliver', ['sales_order_id' => $id, 'payment_amount' => 120], $nonce)->assertJsonPath('sales_order.status', 'delivered');
        $this->write('sales/order/deliver', ['sales_order_id' => $id, 'payment_amount' => 120], $nonce)->assertJsonPath('sales_order.status', 'delivered');
        $this->assertSame(8, (int) $this->rows('products')[0]['stock']);
        $this->assertEquals(120, array_sum(array_column($this->rows('boxes'), 'total')));
        $this->assertCount(1, $this->rows('sales_orders'));
    }
}
