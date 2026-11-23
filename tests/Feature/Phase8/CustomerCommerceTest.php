<?php

namespace Tests\Feature\Phase8;

use App\Tenancy\TenantConnectionManager;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Phase8CommerceSchema;
use Tests\Support\Phase8OrdersTestCase;

class CustomerCommerceTest extends Phase8OrdersTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('platform.storefront_coupons_enabled', true);
        config()->set('platform.storefront_cancellation_enabled', true);
        foreach ($this->stores as $key => $store) {
            Phase8CommerceSchema::create($this->anchors[$key]);
            $context = app(TenantContext::class);
            $context->activateOperation($store);
            app(TenantConnectionManager::class)->connect($context);
            try {
                (require base_path('database/migrations/2026_11_22_000007_create_online_store_customer_cancellations.php'))->up();
            } finally {
                DB::purge($context->connectionName());
                $context->clear();
                DB::setDefaultConnection('mysql');
            }
        }
    }

    private function coupon(string $shop = 'a', array $changes = []): void
    {
        $values = array_replace(['id' => 1, 'code' => 'SAVE20', 'discount_type' => 'percentage', 'discount_value' => 20, 'minimum_order' => 0, 'is_active' => 1, 'eligible_account_type' => 'customer', 'applies_to' => 'retail', 'scope' => 'global'], $changes);
        $keys = array_keys($values);
        $stmt = $this->anchors[$shop]->prepare('INSERT INTO online_store_coupons('.implode(',', $keys).') VALUES('.implode(',', array_fill(0, count($keys), '?')).')');
        $stmt->execute(array_values($values));
    }

    private function couponQuote(string $token, string $shop = 'a', string $code = 'SAVE20')
    {
        return $this->orderCall('POST', $shop, 'checkout/quote', $token, ['city_id' => 1, 'address' => 'Synthetic street 12', 'coupon_code' => $code]);
    }

    private function createOrder(string $token, string $shop = 'a', bool $coupon = false): array
    {
        $quote = ($coupon ? $this->couponQuote($token, $shop) : $this->quote($token, $shop))->assertOk()->json('quote.id');

        return $this->orderCall('POST', $shop, 'checkout/confirm', $token, ['quote_id' => $quote])->assertCreated()->json('order');
    }

    private function cancellation(array $order, array $changes = []): array
    {
        return array_replace(['revision' => $order['cancellation_revision'], 'client_request_id' => (string) Str::uuid()], $changes);
    }

    public function test_actual_coupon_pricing_reserves_once_and_cancel_releases_stock_and_capacity(): void
    {
        $token = $this->ready();
        $this->coupon();
        $db = $this->anchors['a'];
        $quote = $this->couponQuote($token, code: ' save20 ')->assertOk()->assertJsonPath('quote.subtotal', 200)->assertJsonPath('quote.discount', 40)->assertJsonPath('quote.total', 180)->assertJsonPath('quote.coupon_code', 'SAVE20');
        $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM online_store_coupon_redemptions')->fetchColumn());
        $id = $quote->json('quote.id');
        $created = $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $id])->assertCreated()->assertJsonPath('order.discount', 40)->assertJsonPath('order.total', 180)->assertJsonPath('order.can_cancel', true);
        $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $id])->assertOk()->assertJsonPath('replayed', true);
        $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM online_store_coupon_redemptions')->fetchColumn());
        $this->assertSame('reserved', $db->query('SELECT status FROM online_store_coupon_redemptions')->fetchColumn());
        $body = $this->cancellation($created->json('order'));
        $orderId = $created->json('order.id');
        $this->orderCall('POST', 'a', 'orders/'.$orderId.'/cancel', $token, $body)->assertOk()->assertJsonPath('order.status', 'canceled')->assertJsonPath('order.can_cancel', false)->assertJsonPath('replayed', false);
        $this->orderCall('POST', 'a', 'orders/'.$orderId.'/cancel', $token, $body)->assertOk()->assertJsonPath('replayed', true);
        $this->assertSame(0, (int) $db->query('SELECT reserved_qty FROM sales_order_items')->fetchColumn());
        $this->assertSame(7, (int) $db->query('SELECT stock FROM products')->fetchColumn());
        $this->assertSame('released', $db->query('SELECT status FROM online_store_coupon_redemptions')->fetchColumn());
        $this->assertSame(2, (int) $db->query('SELECT COUNT(*) FROM sales_order_status_logs')->fetchColumn());
        $this->assertSame(1, (int) $db->query('SELECT COUNT(*) FROM online_store_customer_cancellations')->fetchColumn());
    }

    public function test_coupon_limits_are_authoritative_and_another_account_consuming_capacity_blocks_confirmation(): void
    {
        $token = $this->ready();
        $this->coupon(changes: ['total_usage_limit' => 1, 'per_user_usage_limit' => 1]);
        $quote = $this->couponQuote($token)->assertOk()->json('quote.id');
        $this->callStore('a', 'register', $this->account(['email' => 'other@example.test']))->assertCreated();
        $other = $this->callStore('a', 'login', ['email' => 'other@example.test', 'password' => 'sample-password'])->assertOk()->json('token');
        $this->collection('PUT', 'a', 'cart', $other, ['listing_id' => 1, 'quantity' => 1])->assertOk();
        $created = $this->createOrder($other, coupon: true);
        $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $quote])->assertUnprocessable();
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM sales_orders')->fetchColumn());
        $this->orderCall('POST', 'a', 'orders/'.$created['id'].'/cancel', $other, $this->cancellation($created))->assertOk();
        $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $quote])->assertCreated();
    }

    public function test_coupon_changes_expiry_target_role_context_minimum_and_request_injection_are_rejected(): void
    {
        $token = $this->ready();
        $this->coupon();
        $db = $this->anchors['a'];
        foreach (['is_active=0', "is_active=1,ends_at='2000-01-01'", "ends_at=NULL,starts_at='2099-01-01'", 'starts_at=NULL,minimum_order=201', "minimum_order=0,eligible_account_type='seller'", "eligible_account_type='customer',applies_to='wholesale'", "applies_to='retail',scope='targeted'"] as $change) {
            $db->exec('UPDATE online_store_coupons SET '.$change);
            $this->couponQuote($token)->assertUnprocessable();
        }
        $db->exec("UPDATE online_store_coupons SET scope='global'");
        $quote = $this->couponQuote($token)->assertOk()->json('quote.id');
        $db->exec('UPDATE online_store_coupons SET discount_value=30');
        $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $quote])->assertStatus(409);
        $this->orderCall('POST', 'a', 'checkout/quote', $token, ['city_id' => 1, 'address' => 'Synthetic street', 'coupon_code' => 'SAVE20', 'discount' => 200])->assertUnprocessable();
        $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM sales_orders')->fetchColumn());
    }

    public function test_targeted_coupon_only_discounts_eligible_lines_and_full_discount_does_not_discount_shipping(): void
    {
        $token = $this->ready();
        $this->coupon(changes: ['scope' => 'targeted', 'discount_type' => 'fixed', 'discount_value' => 500]);
        $db = $this->anchors['a'];
        $db->exec("INSERT INTO online_store_coupon_targets(id,coupon_id,target_type,target_id) VALUES(1,1,'listing',1)");
        $this->couponQuote($token)->assertOk()->assertJsonPath('quote.discount', 200)->assertJsonPath('quote.delivery_fee', 20)->assertJsonPath('quote.total', 20);
        $order = $this->createOrder($token, coupon: true);
        $this->assertSame(200, $order['discount']);
        $this->assertSame(20, $order['total']);
    }

    public function test_store_account_and_origin_ownership_are_enforced_on_cancel_with_colliding_ids(): void
    {
        $a = $this->ready();
        $b = $this->ready('b');
        $this->coupon();
        $this->coupon('b', ['discount_type' => 'fixed', 'discount_value' => 10]);
        $this->couponQuote($a)->assertOk()->assertJsonPath('quote.discount', 40);
        $this->couponQuote($b, 'b')->assertOk()->assertJsonPath('quote.discount', 10);
        $oa = $this->createOrder($a);
        $ob = $this->createOrder($b, 'b');
        $this->assertSame($oa['id'], $ob['id']);
        $this->orderCall('POST', 'b', 'orders/'.$oa['id'].'/cancel', $a, $this->cancellation($oa))->assertUnauthorized();
        $this->orderCall('POST', 'b', 'orders/'.$ob['id'].'/cancel', $b, $this->cancellation($oa))->assertStatus(409);
        $this->callStore('a', 'register', $this->account(['email' => 'other@example.test']))->assertCreated();
        $other = $this->callStore('a', 'login', ['email' => 'other@example.test', 'password' => 'sample-password'])->assertOk()->json('token');
        $this->orderCall('POST', 'a', 'orders/'.$oa['id'].'/cancel', $other, $this->cancellation($oa))->assertNotFound();
        $this->anchors['a']->exec("UPDATE sales_orders SET origin='admin'");
        $this->orderCall('POST', 'a', 'orders/'.$oa['id'].'/cancel', $a, $this->cancellation($oa))->assertNotFound();
    }

    public function test_progressed_financial_dispatched_carrier_return_and_debt_states_cannot_cancel(): void
    {
        $token = $this->ready();
        $order = $this->createOrder($token);
        $db = $this->anchors['a'];
        $body = $this->cancellation($order);
        foreach (['with_delivery', 'delivered', 'archived', 'review', 'returned', 'partial_delivered', 'partial_return', 'stuck', 'alternative_return'] as $status) {
            $db->exec("UPDATE sales_orders SET status='{$status}'");
            $this->orderCall('GET', 'a', 'orders/1', $token)->assertOk()->assertJsonPath('order.can_cancel', false);
            $this->orderCall('POST', 'a', 'orders/1/cancel', $token, $body)->assertStatus(409);
        }
        $db->exec("UPDATE sales_orders SET status='unconfirmed'");
        foreach (['dispatched_qty', 'delivered_qty', 'returned_qty'] as $field) {
            $db->exec('UPDATE sales_order_items SET '.$field.'=1');
            $this->orderCall('GET', 'a', 'orders/1', $token)->assertOk()->assertJsonPath('order.can_cancel', false);
            $this->orderCall('POST', 'a', 'orders/1/cancel', $token, $body)->assertStatus(409);
            $db->exec('UPDATE sales_order_items SET '.$field.'=0');
        }
        foreach (['payment_amount=1', 'financial_posted_at=\'2026-01-01\'', 'stock_deducted_at=\'2026-01-01\''] as $change) {
            $db->exec('UPDATE sales_orders SET '.$change);
            $this->orderCall('POST', 'a', 'orders/1/cancel', $token, $body)->assertStatus(409);
            $db->exec('UPDATE sales_orders SET payment_amount=0,financial_posted_at=NULL,stock_deducted_at=NULL');
        }
        foreach (['sales_order_settlements', 'sales_order_deliveries', 'sales_order_shiply_events'] as $table) {
            $db->exec("INSERT INTO {$table}(id,sales_order_id) VALUES(1,1)");
            $this->orderCall('POST', 'a', 'orders/1/cancel', $token, $body)->assertStatus(409);
            $db->exec('DELETE FROM '.$table);
        }
        $db->exec("INSERT INTO debt_transactions(id,source,source_id) VALUES(1,'sales_order',1)");
        $this->orderCall('POST', 'a', 'orders/1/cancel', $token, $body)->assertStatus(409);
        $db->exec('DELETE FROM debt_transactions');
        $db->exec("INSERT INTO sales_returns(id,return_type,status) VALUES(1,'direct','completed')");
        $db->exec('INSERT INTO sales_return_items(id,sales_order_item_id,sales_return_id) VALUES(1,1,1)');
        $this->orderCall('POST', 'a', 'orders/1/cancel', $token, $body)->assertStatus(409);
        $this->assertSame(2, (int) $db->query('SELECT reserved_qty FROM sales_order_items')->fetchColumn());
    }

    public function test_stale_cancel_requires_review_and_unknown_retry_never_cancels_a_reopened_order(): void
    {
        $token = $this->ready();
        $order = $this->createOrder($token);
        $body = $this->cancellation($order);
        $db = $this->anchors['a'];
        $db->exec("UPDATE sales_orders SET customer_address='New authoritative street'");
        $this->orderCall('POST', 'a', 'orders/1/cancel', $token, $body)->assertStatus(409);
        $fresh = $this->orderCall('GET', 'a', 'orders/1', $token)->assertOk()->json('order');
        $body = $this->cancellation($fresh);
        $this->orderCall('POST', 'a', 'orders/1/cancel', $token, $body)->assertOk();
        $db->exec("UPDATE sales_orders SET status='unconfirmed'");
        $this->orderCall('POST', 'a', 'orders/1/cancel', $token, $body)->assertStatus(409);
        $this->assertSame('unconfirmed', $db->query('SELECT status FROM sales_orders')->fetchColumn());
    }

    public function test_failed_audit_rolls_back_order_reservation_coupon_and_cancel_receipt(): void
    {
        $token = $this->ready();
        $this->coupon();
        $order = $this->createOrder($token, coupon: true);
        $db = $this->anchors['a'];
        $db->exec("CREATE TRIGGER fail_cancel_audit BEFORE INSERT ON online_store_audit_events WHEN NEW.entity_type='customer_order' BEGIN SELECT RAISE(ABORT,'synthetic audit failure'); END");
        $this->orderCall('POST', 'a', 'orders/1/cancel', $token, $this->cancellation($order))->assertStatus(500);
        $this->assertSame('unconfirmed', $db->query('SELECT status FROM sales_orders')->fetchColumn());
        $this->assertSame(2, (int) $db->query('SELECT reserved_qty FROM sales_order_items')->fetchColumn());
        $this->assertSame('reserved', $db->query('SELECT status FROM online_store_coupon_redemptions')->fetchColumn());
        $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM online_store_customer_cancellations')->fetchColumn());
    }

    public function test_flags_selector_and_uuid_reuse_fail_closed_but_confirmed_order_replay_is_preserved(): void
    {
        $token = $this->ready();
        $this->coupon();
        $quote = $this->couponQuote($token)->assertOk()->json('quote.id');
        $order = $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $quote])->assertCreated()->json('order');
        config()->set('platform.storefront_coupons_enabled', false);
        $this->couponQuote($token)->assertStatus(503);
        $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $quote])->assertOk()->assertJsonPath('replayed', true);
        $this->orderCall('POST', 'a', 'orders/1/cancel', $token, $this->cancellation($order) + ['user_id' => 1])->assertForbidden();
        config()->set('platform.storefront_cancellation_enabled', false);
        $this->orderCall('GET', 'a', 'orders/1', $token)->assertOk()->assertJsonPath('order.can_cancel', false);
        $this->orderCall('POST', 'a', 'orders/1/cancel', $token, $this->cancellation($order))->assertStatus(503);
    }

    public function test_targeted_discount_ignores_other_lines_and_failed_order_rolls_back_coupon_reservation(): void
    {
        $token = $this->ready();
        $this->coupon(changes: ['scope' => 'targeted']);
        $db = $this->anchors['a'];
        $db->exec("INSERT INTO online_store_coupon_targets(id,coupon_id,target_type,target_id) VALUES(1,1,'listing',1)");
        $db->exec("INSERT INTO products(id,nameAr,nameEng,nameAbree,descriptionAr,normailPrice,wholesalePrice,stock,product_code) VALUES(2,'Synthetic second','Synthetic second','Synthetic second','Description',50,13,7,'TEST2')");
        $db->exec("INSERT INTO online_store_listings(id,product_id,status,readiness_state) VALUES(2,2,'published','complete')");
        $db->exec('INSERT INTO online_store_category_listing VALUES(2,1)');
        $db->exec('INSERT INTO online_store_media_presentations(id,online_store_listing_id,source_type,store_media_path,is_main,is_visible) SELECT 2,2,source_type,store_media_path,1,1 FROM online_store_media_presentations WHERE id=1');
        $this->collection('PUT', 'a', 'cart', $token, ['listing_id' => 2, 'quantity' => 1])->assertOk();
        $quote = $this->couponQuote($token)->assertOk()->assertJsonPath('quote.subtotal', 250)->assertJsonPath('quote.discount', 40)->assertJsonPath('quote.total', 230)->json('quote.id');
        $db->exec("CREATE TRIGGER fail_commerce_item BEFORE INSERT ON sales_order_items BEGIN SELECT RAISE(ABORT,'synthetic item failure'); END");
        $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $quote])->assertStatus(500);
        $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM sales_orders')->fetchColumn());
        $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM online_store_coupon_redemptions')->fetchColumn());
        $this->assertNull($db->query('SELECT sales_order_id FROM online_store_customer_checkout_quotes')->fetchColumn());
    }

    public function test_one_cancel_uuid_cannot_be_reused_for_another_order(): void
    {
        $token = $this->ready();
        $first = $this->createOrder($token);
        $body = $this->cancellation($first);
        $this->orderCall('POST', 'a', 'orders/1/cancel', $token, $body)->assertOk();
        $this->collection('PUT', 'a', 'cart', $token, ['listing_id' => 1, 'quantity' => 1])->assertOk();
        $second = $this->createOrder($token);
        $this->orderCall('POST', 'a', 'orders/'.$second['id'].'/cancel', $token, $this->cancellation($second, ['client_request_id' => $body['client_request_id']]))->assertStatus(409);
        $this->assertSame('unconfirmed', $this->anchors['a']->query('SELECT status FROM sales_orders WHERE id=2')->fetchColumn());
    }

    public function test_exports_only_actual_synthetic_commerce_dtos(): void
    {
        $exports = [];
        foreach (['a', 'b'] as $shop) {
            $token = $this->ready($shop);
            $this->coupon($shop);
            $quote = $this->couponQuote($token, $shop)->assertOk()->json();
            $created = $this->orderCall('POST', $shop, 'checkout/confirm', $token, ['quote_id' => $quote['quote']['id']])->assertCreated()->json();
            $canceled = $this->orderCall('POST', $shop, 'orders/'.$created['order']['id'].'/cancel', $token, $this->cancellation($created['order']))->assertOk()->json();
            $exports[$shop] = ['quote' => $quote, 'created' => $created, 'canceled' => $canceled];
        }
        if (getenv('RETAIL_PHASE8_COMMERCE_EXPORT') === '1') {
            file_put_contents(base_path('.phase8/commerce-contract.json'), json_encode($exports, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        }
        $this->assertNotSame($exports['a']['quote']['store']['id'], $exports['b']['quote']['store']['id']);
    }
}
