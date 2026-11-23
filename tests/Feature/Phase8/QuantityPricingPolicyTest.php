<?php

namespace Tests\Feature\Phase8;

use App\Http\Requests\OnlineStore\ManageListingRequest;
use App\Models\SalesOrder;
use App\Services\OnlineStore\CouponService;
use App\Tenancy\TenantConnectionManager;
use App\Tenancy\TenantContext;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Tests\Support\Phase8CommerceSchema;
use Tests\Support\Phase8OrdersTestCase;

class QuantityPricingPolicyTest extends Phase8OrdersTestCase
{
    public function test_merchant_listing_request_bounds_quantity_policy_and_still_rejects_price_writes(): void
    {
        $request = new ManageListingRequest;
        $request->setRouteResolver(fn () => (new Route('PATCH', 'online-store/listings/1', fn () => null))->name('online-store.listings.update'));
        $this->assertFalse($request->authorize());
        $rules = $request->rules();
        $valid = ['minimum_sale_quantity' => 5, 'wholesale_min_quantity' => 10, 'wholesale_eligibility' => 'everyone', 'retail_enabled' => true, 'wholesale_enabled' => true];
        $this->assertTrue(Validator::make($valid, $rules)->passes());
        foreach ([['wholesale_min_quantity' => 0], ['wholesale_min_quantity' => 1000], ['wholesale_min_quantity' => 1.5], ['wholesale_eligibility' => 'self_approved'], ['wholesale_enabled' => 'yes'], ['wholesalePrice' => 1], ['stock' => 1]] as $invalid) {
            $this->assertTrue(Validator::make(array_replace($valid, $invalid), $rules)->fails());
        }
        $this->assertTrue(Validator::make(array_replace($valid, ['wholesale_min_quantity' => null, 'wholesale_eligibility' => 'approved_accounts']), $rules)->passes());
    }

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('platform.storefront_wholesale_enabled', true);
        config()->set('platform.storefront_coupons_enabled', true);
        foreach ($this->stores as $key => $store) {
            $this->anchors[$key]->exec('UPDATE products SET stock=100');
            Phase8CommerceSchema::create($this->anchors[$key]);
            // Exercise the real snapshot migration in RAM, including rollback.
            $context = app(TenantContext::class);
            $context->activateOperation($store);
            app(TenantConnectionManager::class)->connect($context);
            try {
                $migration = require base_path('database/migrations/2026_11_23_000006_add_coupon_pricing_snapshot.php');
                $migration->down();
                $migration->up();
            } finally {
                DB::purge($context->connectionName());
                $context->clear();
                DB::setDefaultConnection('mysql');
            }
        }
    }

    private function tier(string $eligibility = 'everyone'): void
    {
        $this->anchors['a']->prepare('UPDATE online_store_listings SET wholesale_min_quantity=10,wholesale_eligibility=?')->execute([$eligibility]);
    }

    private function quantity(string $token, int $quantity): void
    {
        $this->collection('PUT', 'a', 'cart', $token, ['listing_id' => 1, 'quantity' => $quantity])->assertOk();
    }

    private function seller(): void
    {
        $this->anchors['a']->exec('INSERT INTO sellers(id,is_canceled) VALUES(1,0)');
        $this->anchors['a']->exec("INSERT INTO online_store_account_links(user_id,seller_id,role,status,verified_at) VALUES(1,1,'seller','active','2026-11-23')");
    }

    public function test_merchant_can_publish_a_ten_piece_tier_for_any_customer_without_quantity_multiples(): void
    {
        $token = $this->ready();
        $this->tier();
        foreach ([9 => 100, 10 => 13, 11 => 13] as $quantity => $price) {
            $this->quantity($token, $quantity);
            $this->collection('GET', 'a', 'collections', $token)->assertOk()->assertJsonPath('cart.0.unit_price', $price)->assertJsonPath('totals.subtotal', $quantity * $price);
            $this->quote($token)->assertJsonPath('quote.items.0.unit_price', $price)->assertJsonPath('quote.subtotal', $quantity * $price);
        }
        $this->assertSame(0, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM sales_orders')->fetchColumn());
    }

    public function test_merchant_can_restrict_the_same_tier_to_approved_accounts_without_changing_financial_party(): void
    {
        $token = $this->ready();
        $this->tier('approved_accounts');
        $this->quantity($token, 10);
        $this->quote($token)->assertJsonPath('quote.items.0.unit_price', 100);
        $this->seller();
        $quote = $this->quote($token)->assertJsonPath('quote.items.0.unit_price', 13)->json('quote.id');
        $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $quote])->assertCreated();
        $this->assertSame('customer', $this->anchors['a']->query('SELECT partner_type FROM sales_orders')->fetchColumn());
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT partner_id FROM sales_orders')->fetchColumn());
    }

    public function test_minimum_purchase_and_quantity_tier_are_independent_and_policy_change_requires_review(): void
    {
        $token = $this->ready();
        $this->tier();
        $this->anchors['a']->exec('UPDATE online_store_listings SET minimum_sale_quantity=5');
        $this->quantity($token, 4);
        $this->orderCall('POST', 'a', 'checkout/quote', $token, ['city_id' => 1, 'address' => 'Synthetic street'])->assertUnprocessable();
        $this->quantity($token, 5);
        $this->quote($token)->assertJsonPath('quote.items.0.unit_price', 100);
        $this->quantity($token, 10);
        $quote = $this->quote($token)->assertJsonPath('quote.items.0.unit_price', 13)->json('quote.id');
        $this->anchors['a']->exec('UPDATE online_store_listings SET wholesale_min_quantity=11');
        $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $quote])->assertStatus(409);
        $this->assertSame(0, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM sales_orders')->fetchColumn());
    }

    public function test_store_and_product_channels_override_quantity_or_account_privileges(): void
    {
        $token = $this->ready();
        $this->tier();
        $this->quantity($token, 10);
        $this->anchors['a']->exec("UPDATE online_store_settings SET sales_mode='retail'");
        $this->quote($token)->assertJsonPath('quote.items.0.unit_price', 100);
        $this->anchors['a']->exec("UPDATE online_store_settings SET sales_mode='wholesale'");
        $this->quantity($token, 9);
        $this->orderCall('POST', 'a', 'checkout/quote', $token, ['city_id' => 1, 'address' => 'Synthetic street'])->assertUnprocessable();
        $this->quantity($token, 10);
        $this->quote($token)->assertJsonPath('quote.items.0.unit_price', 13);
        $this->anchors['a']->exec('UPDATE online_store_listings SET wholesale_enabled=0');
        $this->orderCall('POST', 'a', 'checkout/quote', $token, ['city_id' => 1, 'address' => 'Synthetic street'])->assertUnprocessable();
        $this->anchors['a']->exec("UPDATE online_store_settings SET sales_mode='both'");
        $this->quote($token)->assertJsonPath('quote.items.0.unit_price', 100);
    }

    public function test_tier_combines_variants_but_direct_purchase_never_borrows_saved_cart_quantity(): void
    {
        $token = $this->ready();
        $this->tier();
        $db = $this->anchors['a'];
        $db->exec("INSERT INTO sizes(id,itemId,size) VALUES(1,1,'M')");
        $db->exec("INSERT INTO size_colors(id,sizeId,colorAr,normailPrice,wholesalePrice,stock) VALUES(1,1,'Black',100,20,50),(2,1,'White',120,30,50)");
        $body = ['city_id' => 1, 'address' => 'Synthetic street', 'items' => [
            ['listing_id' => 1, 'quantity' => 5, 'size_id' => 1, 'size_color_id' => 1], ['listing_id' => 1, 'quantity' => 5, 'size_id' => 1, 'size_color_id' => 2],
        ]];
        $this->orderCall('POST', 'a', 'checkout/quote', $token, $body)->assertOk()->assertJsonPath('quote.items.0.unit_price', 20)->assertJsonPath('quote.items.1.unit_price', 30)->assertJsonPath('quote.subtotal', 250);
        $body['items'] = [['listing_id' => 1, 'quantity' => 1, 'size_id' => 1, 'size_color_id' => 1]];
        $this->orderCall('POST', 'a', 'checkout/quote', $token, $body)->assertOk()->assertJsonPath('quote.items.0.unit_price', 100);
    }

    public function test_mixed_price_coupon_only_discounts_eligible_lines_and_keeps_accepted_context_for_application(): void
    {
        $token = $this->ready();
        $this->tier();
        $this->quantity($token, 10);
        $db = $this->anchors['a'];
        $db->exec("INSERT INTO products(id,nameAr,descriptionAr,normailPrice,wholesalePrice,stock) VALUES(2,'Second','Synthetic second',200,20,100)");
        $db->exec("INSERT INTO online_store_listings(id,product_id,status,readiness_state) VALUES(2,2,'published','complete')");
        $db->exec('INSERT INTO online_store_category_listing VALUES(2,1)');
        $db->prepare("INSERT INTO online_store_media_presentations(id,online_store_listing_id,source_type,store_media_path,is_main,is_visible) VALUES(2,2,'store_specific',?,1,1)")
            ->execute(['tenants/'.$this->stores['a']->id.'/public/second.png']);
        $this->collection('PUT', 'a', 'cart', $token, ['listing_id' => 2, 'quantity' => 1])->assertOk();
        $db->exec("INSERT INTO online_store_coupons(id,code,discount_type,discount_value,eligible_account_type,applies_to) VALUES(1,'BULK50','percentage',50,'both','wholesale')");
        $quote = $this->orderCall('POST', 'a', 'checkout/quote', $token, ['city_id' => 1, 'address' => 'Synthetic street', 'coupon_code' => 'BULK50'])->assertOk()
            ->assertJsonPath('quote.subtotal', 330)->assertJsonPath('quote.discount', 65)->assertJsonPath('quote.total', 285)->json('quote.id');
        $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $quote])->assertCreated()->assertJsonPath('order.total', 285);
        $snapshot = json_decode($db->query('SELECT pricing_snapshot FROM online_store_coupon_redemptions')->fetchColumn(), true);
        $this->assertSame(['1:0:0' => 'wholesale', '2:0:0' => 'retail'], $snapshot);
        $db->exec("UPDATE online_store_settings SET sales_mode='retail'");
        $context = app(TenantContext::class);
        $context->activateOperation($this->stores['a']);
        app(TenantConnectionManager::class)->connect($context);
        try {
            app(CouponService::class)->markApplied(SalesOrder::findOrFail(1));
        } finally {
            DB::purge($context->connectionName());
            $context->clear();
            DB::setDefaultConnection('mysql');
        }
        $this->assertSame('applied', $db->query('SELECT status FROM online_store_coupon_redemptions')->fetchColumn());
    }

    public function test_public_tier_visibility_is_an_explicit_merchant_choice_and_wholesale_only_hides_unapproved_prices(): void
    {
        $token = $this->ready();
        $this->tier('approved_accounts');
        $this->flushHeaders();
        $this->getStore('a', 'catalog')->assertOk()->assertJsonPath('rows.0.quantity_pricing.eligible', false)->assertJsonPath('rows.0.quantity_pricing.wholesale_unit_price', null);
        $this->seller();
        $this->collection('GET', 'a', 'catalog', $token)->assertOk()->assertJsonPath('rows.0.quantity_pricing.eligible', true)->assertJsonPath('rows.0.quantity_pricing.wholesale_unit_price', 13)->assertJsonPath('rows.0.account_role', 'customer');
        $this->flushHeaders();
        $this->getStore('a', 'catalog')->assertOk()->assertJsonPath('rows.0.quantity_pricing.wholesale_unit_price', null);
        $this->anchors['a']->exec("UPDATE online_store_settings SET sales_mode='wholesale'");
        $this->flushHeaders();
        $this->getStore('a', 'catalog')->assertOk()->assertJsonCount(0, 'rows');
        $this->getStore('a', 'catalog-products/1')->assertNotFound();
        $this->collection('GET', 'a', 'catalog', $token)->assertOk()->assertJsonPath('rows.0.normailPrice', 13)->assertJsonPath('rows.0.minimum_purchase_quantity', 10);
        $this->tier('everyone');
        $this->flushHeaders();
        $this->getStore('a', 'catalog-products/1')->assertOk()->assertJsonPath('item.normailPrice', 13)->assertJsonPath('item.quantity_pricing.wholesale_unit_price', 13)->assertJsonPath('item.account_role', 'guest');
    }

    public function test_export_actual_synthetic_quantity_contract_without_tokens(): void
    {
        $token = $this->ready();
        $this->tier('approved_accounts');
        $this->anchors['a']->exec('UPDATE online_store_listings SET minimum_sale_quantity=5');
        $bundle = ['schema' => 1, 'synthetic' => true];
        $this->flushHeaders();
        $bundle['bootstrap'] = $this->getStore('a', 'bootstrap')->assertOk()->json();
        $bundle['categories'] = $this->getStore('a', 'categories')->assertOk()->json();
        $bundle['restricted_guest'] = $this->getStore('a', 'catalog-products/1')->assertOk()->json('item');
        $this->seller();
        $bundle['user'] = $this->callStore('a', 'me', [], $token)->assertOk()->json('user');
        $bundle['approved'] = $this->collection('GET', 'a', 'products/1', $token)->assertOk()->json('item');
        $this->tier('everyone');
        $this->flushHeaders();
        $bundle['everyone'] = $this->getStore('a', 'catalog-products/1')->assertOk()->json('item');
        $this->anchors['a']->exec("UPDATE online_store_settings SET sales_mode='wholesale'");
        $this->flushHeaders();
        $bundle['wholesale_only'] = $this->getStore('a', 'catalog-products/1')->assertOk()->json('item');
        $this->anchors['a']->exec("UPDATE online_store_settings SET sales_mode='both'");
        $this->anchors['a']->exec("UPDATE online_store_listings SET wholesale_min_quantity=NULL,wholesale_eligibility='approved_accounts'");
        $this->flushHeaders();
        $bundle['public_no_tier'] = $this->getStore('a', 'catalog-products/1')->assertOk()->json('item');
        $bundle['private_customer_no_tier'] = $this->collection('GET', 'a', 'products/1', $token)->assertOk()->json('item');
        $this->flushHeaders();
        $bundle['private_seller_no_tier'] = $this->json('GET', '/api/platform/customer/stores/store-a/products/1', [],
            ['X-Store-ID' => $this->stores['a']->id, 'Authorization' => 'Bearer '.$token, 'X-Store-Account-Role' => 'seller'])->assertOk()->json('item');
        $this->tier('everyone');
        $this->anchors['a']->exec("INSERT INTO online_store_promotions(id,name,is_active,applies_to,scope,discount_type,discount_value,priority) VALUES(1,'Retail',1,'retail','global','percentage',10,1),(2,'Wholesale',1,'wholesale','global','percentage',50,1)");
        $this->flushHeaders();
        $bundle['promotion_everyone'] = $this->getStore('a', 'catalog-products/1')->assertOk()
            ->assertJsonPath('item.normailPrice', 90)->assertJsonPath('item.quantity_pricing.wholesale_unit_price', 6.5)->assertJsonPath('item.quantity_pricing.wholesale_old_price', 13)->json('item');
        $this->assertStringNotContainsString('rsc_', json_encode($bundle));
        if (getenv('RETAIL_PHASE8_POLICY_EXPORT') === '1') {
            file_put_contents(base_path('.phase8/quantity-policy-contract.json'), json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
        }
    }
}
