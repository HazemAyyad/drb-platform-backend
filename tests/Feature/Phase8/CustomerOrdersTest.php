<?php

namespace Tests\Feature\Phase8;

use App\Services\SalesOrderNotificationService;
use App\Tenancy\TenantConnectionManager;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Mockery;
use Tests\Support\Phase8CollectionsTestCase;
use Tests\Support\Phase8OrderSchema;

class CustomerOrdersTest extends Phase8CollectionsTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('platform.storefront_orders_enabled', true);
        config()->set('platform.storefront_checkout_enabled', true);
        $notifications = Mockery::mock(SalesOrderNotificationService::class);
        $notifications->shouldNotReceive('notifyStatusChange');
        $this->app->instance(SalesOrderNotificationService::class, $notifications);
        foreach ($this->stores as $key => $store) {
            Phase8OrderSchema::create($this->anchors[$key]);
            $context = app(TenantContext::class);
            $context->activateOperation($store);
            app(TenantConnectionManager::class)->connect($context);
            try {
                (require base_path('database/migrations/2026_11_22_000003_create_online_store_customer_checkout_quotes.php'))->up();
            } finally {
                DB::purge($context->connectionName());
                $context->clear();
                DB::setDefaultConnection('mysql');
            }
        }
    }

    private function orderCall(string $method, string $shop, string $resource, ?string $token, array $body = [])
    {
        return $this->collection($method, $shop, $resource, $token, $body);
    }

    private function ready(string $shop = 'a'): string
    {
        $this->create($shop);
        $token = $this->login($shop);
        $this->collection('PUT', $shop, 'cart', $token, ['listing_id' => 1, 'quantity' => 2])->assertOk();

        return $token;
    }

    private function quote(string $token, string $shop = 'a')
    {
        return $this->orderCall('POST', $shop, 'checkout/quote', $token, ['city_id' => 1, 'address' => 'Synthetic street 12'])->assertOk();
    }

    public function test_actual_cash_checkout_creates_one_order_reserves_stock_and_replays_safely(): void
    {
        $token = $this->ready();
        $this->orderCall('GET', 'a', 'checkout/options', $token)->assertOk()->assertJsonPath('cities.0.delivery_fee', 20);
        $quote = $this->quote($token)->assertJsonPath('quote.subtotal', 200)->assertJsonPath('quote.total', 220)->json('quote.id');
        $this->assertSame(0, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM sales_orders')->fetchColumn());
        $first = $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $quote])->assertCreated()
            ->assertJsonPath('order.total', 220)->assertJsonPath('order.status', 'unconfirmed')->assertJsonPath('replayed', false);
        $id = $first->json('order.id');
        $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $quote])->assertOk()->assertJsonPath('order.id', $id)->assertJsonPath('replayed', true);
        $db = $this->anchors['a'];
        $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM sales_orders')->fetchColumn());
        $this->assertSame(2, (int) $db->query('SELECT reserved_qty FROM sales_order_items')->fetchColumn());
        $this->assertSame(7, (int) $db->query('SELECT stock FROM products')->fetchColumn());
        $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM online_store_customer_cart_lines')->fetchColumn());
        $this->orderCall('GET', 'a', 'orders', $token)->assertOk()->assertJsonPath('orders.0.id', $id);
        $this->orderCall('GET', 'a', 'orders/'.$id, $token)->assertOk()->assertJsonPath('order.history.0.status', 'unconfirmed')->assertJsonMissingPath('order.created_by');
    }

    public function test_price_fee_cart_and_expiry_changes_require_new_review_without_order_effects(): void
    {
        $token = $this->ready();
        foreach (['price', 'fee', 'cart', 'expired'] as $case) {
            $quote = $this->quote($token)->json('quote.id');
            if ($case === 'price') {
                $this->anchors['a']->exec('UPDATE products SET normailPrice=110');
            }
            if ($case === 'fee') {
                $this->anchors['a']->exec('UPDATE city_delivery_fees SET fee=30');
            }
            if ($case === 'cart') {
                $this->collection('PUT', 'a', 'cart', $token, ['listing_id' => 1, 'quantity' => 1])->assertOk();
            }
            if ($case === 'expired') {
                $this->anchors['a']->exec("UPDATE online_store_customer_checkout_quotes SET expires_at='2000-01-01'");
            }
            $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $quote])->assertStatus(409);
        }
        $this->assertSame(0, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM sales_orders')->fetchColumn());
    }

    public function test_insufficient_or_hidden_stock_is_rejected_at_confirmation_without_partial_order(): void
    {
        $token = $this->ready();
        $quote = $this->quote($token)->json('quote.id');
        $this->anchors['a']->exec('UPDATE products SET stock=1');
        $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $quote])->assertUnprocessable();
        $this->anchors['a']->exec("UPDATE online_store_listings SET status='draft'");
        $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $quote])->assertUnprocessable();
        $this->assertSame(0, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM sales_order_items')->fetchColumn());
    }

    public function test_quotes_and_orders_are_private_between_shops_and_accounts_with_same_ids(): void
    {
        $a = $this->ready('a');
        $b = $this->ready('b');
        $qa = $this->quote($a, 'a')->json('quote.id');
        $this->orderCall('POST', 'b', 'checkout/confirm', $b, ['quote_id' => $qa])->assertNotFound();
        $oa = $this->orderCall('POST', 'a', 'checkout/confirm', $a, ['quote_id' => $qa])->assertCreated()->json('order.id');
        $qb = $this->quote($b, 'b')->json('quote.id');
        $this->orderCall('POST', 'b', 'checkout/confirm', $b, ['quote_id' => $qb])->assertCreated()->assertJsonPath('order.id', $oa)->assertJsonPath('order.total', 460);
        $this->callStore('a', 'register', $this->account(['email' => 'second@example.test']))->assertCreated();
        $second = $this->callStore('a', 'login', ['email' => 'second@example.test', 'password' => 'sample-password'])->assertOk()->json('token');
        $this->orderCall('GET', 'a', 'orders', $second)->assertOk()->assertJsonCount(0, 'orders');
        $this->orderCall('GET', 'a', 'orders/'.$oa, $second)->assertNotFound();
        $this->orderCall('POST', 'a', 'checkout/confirm', $second, ['quote_id' => $qa])->assertNotFound();
        $this->orderCall('GET', 'b', 'orders/'.$oa, $a)->assertUnauthorized();
    }

    public function test_unsupported_prices_payment_identity_guest_and_disabled_paths_fail_closed(): void
    {
        $token = $this->ready();
        $this->orderCall('POST', 'a', 'checkout/quote', $token, ['city_id' => 1, 'address' => '          '])->assertUnprocessable();
        $this->orderCall('GET', 'a', 'orders', null)->assertUnauthorized();
        $this->orderCall('GET', 'a', 'orders', $this->tokens['a'])->assertUnauthorized();
        $this->orderCall('POST', 'a', 'checkout/quote', $token, ['city_id' => 1, 'address' => 'Synthetic street', 'price' => 1])->assertUnprocessable();
        $this->orderCall('POST', 'a', 'checkout/quote', $token, ['city_id' => 1, 'address' => 'Synthetic street', 'payment_type' => 'credit'])->assertUnprocessable();
        $this->orderCall('GET', 'a', 'orders?user_id=2', $token)->assertForbidden();
        config()->set('platform.storefront_checkout_enabled', false);
        $this->orderCall('GET', 'a', 'checkout/options', $token)->assertStatus(503);
        $this->orderCall('GET', 'a', 'orders', $token)->assertOk();
        config()->set('platform.storefront_orders_enabled', false);
        $this->orderCall('GET', 'a', 'orders', $token)->assertStatus(503);
    }

    public function test_consumed_quote_never_clears_new_cart_on_retry_and_old_second_quote_cannot_duplicate(): void
    {
        $token = $this->ready();
        $q1 = $this->quote($token)->json('quote.id');
        $q2 = $this->quote($token)->json('quote.id');
        $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $q1])->assertCreated();
        $this->collection('PUT', 'a', 'cart', $token, ['listing_id' => 1, 'quantity' => 2])->assertOk();
        $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $q1])->assertOk();
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM online_store_customer_cart_lines')->fetchColumn());
        $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $q2])->assertStatus(409);
    }

    public function test_transaction_failure_rolls_back_order_reservation_serial_and_cart_removal(): void
    {
        $token = $this->ready();
        $quote = $this->quote($token)->json('quote.id');
        $this->anchors['a']->exec("CREATE TRIGGER fail_status BEFORE INSERT ON sales_order_status_logs BEGIN SELECT RAISE(ABORT,'synthetic status failure'); END");
        $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $quote])->assertStatus(500);
        foreach (['sales_orders', 'sales_order_items', 'document_serials'] as $table) {
            $this->assertSame(0, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM '.$table)->fetchColumn());
        }
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM online_store_customer_cart_lines')->fetchColumn());
        $this->assertFalse(app(TenantContext::class)->active());
    }

    public function test_unknown_fees_cod_currency_and_maintenance_are_not_silently_bypassed(): void
    {
        $token = $this->ready();
        $this->anchors['a']->exec("INSERT INTO cities(id,name_ar,is_active) VALUES(2,'بدون سعر',1)");
        $this->orderCall('GET', 'a', 'checkout/options', $token)->assertOk()->assertJsonCount(1, 'cities');
        $this->orderCall('POST', 'a', 'checkout/quote', $token, ['city_id' => 2, 'address' => 'Synthetic street'])->assertUnprocessable();
        $this->anchors['a']->exec('UPDATE online_store_settings SET cod_enabled=0');
        $this->orderCall('GET', 'a', 'checkout/options', $token)->assertStatus(503);
        $this->anchors['a']->exec('UPDATE online_store_settings SET cod_enabled=1');
        $this->stores['a']->forceFill(['currency' => 'USD'])->save();
        $this->orderCall('GET', 'a', 'checkout/options', $token)->assertStatus(503);
        $this->stores['a']->forceFill(['currency' => 'ILS'])->save();
        $this->anchors['a']->exec('UPDATE online_store_settings SET maintenance_mode=1');
        $this->orderCall('GET', 'a', 'orders', $token)->assertForbidden();
    }

    public function test_actual_variant_price_promotion_minimum_and_reservation_are_consistent(): void
    {
        $token = $this->ready();
        $db = $this->anchors['a'];
        $db->exec("INSERT INTO sizes(id,itemId,size) VALUES(1,1,'M')");
        $db->exec("INSERT INTO size_colors(id,sizeId,colorAr,normailPrice,wholesalePrice,stock) VALUES(1,1,'Black',50,12,3)");
        $db->exec("INSERT INTO online_store_promotions(id,name,is_active,applies_to,scope,discount_type,discount_value,priority) VALUES(1,'synthetic',1,'retail','global','percentage',10,1)");
        $this->collection('PUT', 'a', 'cart', $token, ['listing_id' => 1, 'quantity' => 0])->assertOk();
        $this->collection('PUT', 'a', 'cart', $token, ['listing_id' => 1, 'quantity' => 2, 'size_id' => 1, 'size_color_id' => 1])->assertOk();
        $db->exec('UPDATE online_store_settings SET minimum_order=100');
        $this->orderCall('POST', 'a', 'checkout/quote', $token, ['city_id' => 1, 'address' => 'Synthetic street'])->assertUnprocessable();
        $db->exec('UPDATE online_store_settings SET minimum_order=0');
        $quote = $this->quote($token)->assertJsonPath('quote.items.0.unit_price', 45)->assertJsonPath('quote.total', 110)->json('quote.id');
        $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $quote])->assertCreated()->assertJsonPath('order.total', 110);
        $this->assertSame(2, (int) $db->query('SELECT reserved_qty FROM sales_order_items')->fetchColumn());
        $this->assertSame(1, (int) $db->query('SELECT size_color_id FROM sales_order_items')->fetchColumn());
        $this->assertSame(10.0, (float) $db->query('SELECT discount_amount FROM online_store_promotion_redemptions')->fetchColumn());
    }

    public function test_tracking_uses_current_status_and_quote_creation_has_a_bounded_active_limit(): void
    {
        $token = $this->ready();
        for ($i = 0; $i < 10; $i++) {
            $quote = $this->quote($token)->json('quote.id');
        }
        $this->orderCall('POST', 'a', 'checkout/quote', $token, ['city_id' => 1, 'address' => 'Synthetic street'])->assertStatus(429);
        $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $quote])->assertCreated();
        $this->anchors['a']->exec("UPDATE sales_orders SET status='confirmed', notes='Private staff note'");
        $this->anchors['a']->exec("INSERT INTO sales_order_status_logs(sales_order_id,to_status,note,created_at) VALUES(1,'confirmed','Private internal log','2026-11-22 15:00:00')");
        $body = $this->orderCall('GET', 'a', 'orders/1', $token)->assertOk()->assertJsonPath('order.status', 'confirmed')->assertJsonCount(2, 'order.history')->getContent();
        $this->assertStringNotContainsString('Private', $body);
        $this->orderCall('GET', 'a', 'orders', $token)->assertOk()->assertJsonPath('orders.0.status', 'confirmed');
        $this->orderCall('GET', 'a', 'orders?page=2', $token)->assertOk()->assertJsonPath('pagination.total', 1)->assertJsonCount(0, 'orders');
    }

    public function test_export_synthetic_order_contract_without_tokens_or_internal_order_fields(): void
    {
        $bundle = ['schema' => 1, 'synthetic' => true];
        foreach (['a', 'b'] as $key) {
            $token = $this->ready($key);
            $this->flushHeaders();
            foreach (['bootstrap', 'catalog', 'categories'] as $endpoint) {
                $bundle[$key][$endpoint] = $this->getStore($key, $endpoint)->assertOk()->json();
            }
            $bundle[$key]['options'] = $this->orderCall('GET', $key, 'checkout/options', $token)->assertOk()->json();
            $bundle[$key]['collections'] = $this->collection('GET', $key, 'collections', $token)->assertOk()->json();
            $bundle[$key]['quote'] = $this->quote($token, $key)->json();
            $bundle[$key]['confirmed'] = $this->orderCall('POST', $key, 'checkout/confirm', $token, ['quote_id' => $bundle[$key]['quote']['quote']['id']])->assertCreated()->json();
            $bundle[$key]['orders'] = $this->orderCall('GET', $key, 'orders', $token)->assertOk()->json();
            $bundle[$key]['detail'] = $this->orderCall('GET', $key, 'orders/1', $token)->assertOk()->json();
        }
        if (getenv('RETAIL_PHASE8_ORDERS_EXPORT') === '1') {
            file_put_contents(base_path('.phase8/orders-contract.json'), json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }
        $this->assertStringNotContainsString('token', json_encode($bundle));
        $this->assertStringNotContainsString('created_by', json_encode($bundle));
    }
}
