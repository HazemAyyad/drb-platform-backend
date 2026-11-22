<?php

namespace Tests\Feature\Phase8;

use App\Tenancy\TenantConnectionManager;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Phase8CustomerTestCase;

class CustomerCollectionsTest extends Phase8CustomerTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('platform.storefront_collections_enabled', true);
        foreach ($this->stores as $store) {
            $context = app(TenantContext::class);
            $context->activateOperation($store);
            app(TenantConnectionManager::class)->connect($context);
            try {
                foreach (['2026_10_07_000001_create_online_store_favorites_table.php', '2026_11_22_000002_create_online_store_customer_cart_lines.php'] as $file) {
                    (require base_path('database/migrations/'.$file))->up();
                }
            } finally {
                DB::purge($context->connectionName());
                $context->clear();
                DB::setDefaultConnection('mysql');
            }
        }
    }

    private function collection(string $method, string $shop, string $resource, ?string $token, array $body = [])
    {
        $this->flushHeaders();

        return $this->json($method, '/api/platform/customer/stores/store-'.$shop.'/'.$resource, $body,
            ['X-Store-ID' => $this->stores[$shop]->id, ...($token ? ['Authorization' => 'Bearer '.$token] : [])]);
    }

    public function test_cart_and_favorites_are_idempotent_saved_intent_with_current_retail_prices(): void
    {
        $this->create();
        $token = $this->login();
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->collection('PUT', 'a', 'cart', $token, ['listing_id' => 1, 'quantity' => 2])->assertOk()
                ->assertJsonCount(1, 'cart')->assertJsonPath('cart.0.unit_price', 100)->assertJsonPath('totals.subtotal', 200);
            $this->collection('PUT', 'a', 'favorites', $token, ['listing_id' => 1, 'is_favorite' => true])->assertOk()->assertJsonCount(1, 'favorites');
        }
        $body = $this->collection('GET', 'a', 'collections', $token)->assertOk()->assertJsonPath('user_id', 1)->json();
        $this->assertStringNotContainsString('wholesalePrice', json_encode($body));
        $this->assertStringNotContainsString('storePrices', json_encode($body));
        $this->assertSame(7, (int) $this->anchors['a']->query('SELECT stock FROM products')->fetchColumn());
        $this->assertSame(0, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM sales_orders')->fetchColumn());
        $this->collection('PUT', 'a', 'favorites', $token, ['listing_id' => 1, 'is_favorite' => false])->assertOk()->assertJsonCount(0, 'favorites');
        $this->collection('PUT', 'a', 'cart', $token, ['listing_id' => 1, 'quantity' => 0])->assertOk()->assertJsonCount(0, 'cart');
    }

    public function test_two_shops_with_colliding_users_and_products_cannot_share_or_delete_lists(): void
    {
        $this->create('a');
        $this->create('b');
        $a = $this->login('a');
        $b = $this->login('b');
        $this->collection('PUT', 'a', 'cart', $a, ['listing_id' => 1, 'quantity' => 2])->assertOk();
        $this->collection('PUT', 'a', 'favorites', $a, ['listing_id' => 1, 'is_favorite' => true])->assertOk();
        $this->collection('GET', 'b', 'collections', $b)->assertOk()->assertJsonCount(0, 'cart')->assertJsonCount(0, 'favorites');
        $before = count($this->queries);
        $this->collection('DELETE', 'b', 'cart', $a)->assertUnauthorized();
        $this->assertCount($before, $this->queries);
        $forged = str_replace($this->stores['a']->id, $this->stores['b']->id, $a);
        $this->collection('GET', 'b', 'collections', $forged)->assertUnauthorized();
        $this->collection('PUT', 'b', 'cart', $b, ['listing_id' => 1, 'quantity' => 1])->assertOk()->assertJsonPath('totals.subtotal', 220);
        $this->collection('GET', 'a', 'collections', $a)->assertOk()->assertJsonPath('totals.subtotal', 200)->assertJsonCount(1, 'favorites');
    }

    public function test_another_customer_in_the_same_shop_cannot_see_or_mutate_previous_customer_lists(): void
    {
        $this->create();
        $first = $this->login();
        $this->collection('PUT', 'a', 'cart', $first, ['listing_id' => 1, 'quantity' => 1])->assertOk();
        $this->collection('PUT', 'a', 'favorites', $first, ['listing_id' => 1, 'is_favorite' => true])->assertOk();
        $this->callStore('a', 'register', $this->account(['email' => 'other@example.test']))->assertCreated();
        $second = $this->callStore('a', 'login', ['email' => 'other@example.test', 'password' => 'sample-password'])->assertOk()->json('token');
        $this->collection('GET', 'a', 'collections', $second)->assertOk()->assertJsonPath('user_id', 2)->assertJsonCount(0, 'cart');
        $this->collection('DELETE', 'a', 'cart', $second)->assertOk();
        $this->collection('PUT', 'a', 'favorites', $second, ['listing_id' => 1, 'is_favorite' => false])->assertOk();
        $this->collection('GET', 'a', 'collections', $first)->assertOk()->assertJsonCount(1, 'cart')->assertJsonCount(1, 'favorites');
        $this->collection('PUT', 'a', 'cart', $second, ['listing_id' => 1, 'quantity' => 1, 'user_id' => 1])->assertForbidden();
    }

    public function test_no_guest_admin_legacy_or_revoked_token_can_access_customer_lists(): void
    {
        foreach ([null, '1|legacy', $this->tokens['a'], 'rps_invalid'] as $token) {
            $this->collection('GET', 'a', 'collections', $token)->assertUnauthorized();
        }
        $this->create();
        $token = $this->login();
        $this->callStore('a', 'logout', token: $token)->assertOk();
        $this->collection('GET', 'a', 'collections', $token)->assertUnauthorized();
    }

    public function test_prices_and_stock_are_revalidated_without_double_discounts_or_fake_subtotals(): void
    {
        $this->create();
        $token = $this->login();
        $this->collection('PUT', 'a', 'cart', $token, ['listing_id' => 1, 'quantity' => 2])->assertOk();
        $this->anchors['a']->exec("INSERT INTO online_store_promotions(id,name,is_active,applies_to,scope,discount_type,discount_value,priority) VALUES(1,'synthetic',1,'retail','global','percentage',10,1)");
        $this->collection('GET', 'a', 'collections', $token)->assertOk()->assertJsonPath('cart.0.unit_price', 90)->assertJsonPath('totals.subtotal', 180);
        $this->anchors['a']->exec('UPDATE products SET stock=1');
        $this->collection('GET', 'a', 'collections', $token)->assertOk()->assertJsonPath('cart.0.available', false)->assertJsonPath('totals.subtotal', null);
        $this->collection('PUT', 'a', 'cart', $token, ['listing_id' => 1, 'quantity' => 3])->assertUnprocessable();
        $this->collection('PUT', 'a', 'cart', $token, ['listing_id' => 1, 'quantity' => 1, 'price' => 1])->assertUnprocessable();
        $this->collection('PUT', 'a', 'cart', $token, ['listing_id' => 1, 'quantity' => 1])->assertOk()->assertJsonPath('totals.subtotal', 90);
    }

    public function test_variants_must_belong_to_the_product_and_share_the_online_stock_limit(): void
    {
        $this->create();
        $token = $this->login();
        $db = $this->anchors['a'];
        $db->exec("INSERT INTO sizes(id,itemId,size) VALUES(1,1,'M')");
        $db->exec("INSERT INTO size_colors(id,sizeId,colorAr,normailPrice,wholesalePrice,stock) VALUES(1,1,'Black',50,12,3),(2,1,'White',80,15,4)");
        $db->exec('UPDATE online_store_listings SET online_stock_limit=2');
        $this->collection('PUT', 'a', 'cart', $token, ['listing_id' => 1, 'quantity' => 1])->assertUnprocessable();
        $this->collection('PUT', 'a', 'cart', $token, ['listing_id' => 1, 'size_id' => 99, 'size_color_id' => 1, 'quantity' => 1])->assertUnprocessable();
        $this->collection('PUT', 'a', 'cart', $token, ['listing_id' => 1, 'size_id' => 1, 'size_color_id' => 1, 'quantity' => 1])->assertOk()->assertJsonPath('cart.0.unit_price', 50);
        $this->collection('PUT', 'a', 'cart', $token, ['listing_id' => 1, 'size_id' => 1, 'size_color_id' => 2, 'quantity' => 2])->assertUnprocessable();
        $response = $this->collection('PUT', 'a', 'cart', $token, ['listing_id' => 1, 'size_id' => 1, 'size_color_id' => 2, 'quantity' => 1])->assertOk()->assertJsonPath('totals.subtotal', 130);
        if (getenv('RETAIL_PHASE8_COLLECTION_EXPORT') === '1') {
            file_put_contents(base_path('.phase8/collections-variants.json'), json_encode($response->json(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }
    }

    public function test_hidden_or_removed_options_remain_removable_without_stale_product_data(): void
    {
        $this->create();
        $token = $this->login();
        $this->collection('PUT', 'a', 'cart', $token, ['listing_id' => 1, 'quantity' => 1])->assertOk();
        $this->collection('PUT', 'a', 'favorites', $token, ['listing_id' => 1, 'is_favorite' => true])->assertOk();
        $this->anchors['a']->exec("UPDATE online_store_listings SET status='draft'");
        $this->collection('GET', 'a', 'collections', $token)->assertOk()->assertJsonPath('cart.0.item', null)->assertJsonPath('cart.0.unit_price', null)->assertJsonPath('favorites.0.item', null);
        $this->collection('PUT', 'a', 'cart', $token, ['listing_id' => 1, 'quantity' => 2])->assertNotFound();
        $this->collection('DELETE', 'a', 'cart', $token)->assertOk()->assertJsonCount(0, 'cart');
        $this->collection('PUT', 'a', 'favorites', $token, ['listing_id' => 1, 'is_favorite' => false])->assertOk()->assertJsonCount(0, 'favorites');
    }

    public function test_feature_gate_and_store_maintenance_close_lists_and_cleanup_context(): void
    {
        $this->create();
        $token = $this->login();
        config()->set('platform.storefront_collections_enabled', false);
        $this->collection('GET', 'a', 'collections', $token)->assertStatus(503);
        config()->set('platform.storefront_collections_enabled', true);
        $this->anchors['a']->exec('UPDATE online_store_settings SET maintenance_mode=1');
        $this->collection('PUT', 'a', 'cart', $token, ['listing_id' => 1, 'quantity' => 1])->assertForbidden();
        $this->assertFalse(app(TenantContext::class)->active());
        $this->assertSame('mysql', DB::getDefaultConnection());
    }

    public function test_exported_collection_contract_is_synthetic_and_contains_no_session_tokens(): void
    {
        $bundle = ['schema' => 1, 'synthetic' => true];
        foreach (['a', 'b'] as $key) {
            $this->create($key);
            $token = $this->login($key);
            $this->flushHeaders();
            foreach (['bootstrap', 'catalog', 'categories'] as $endpoint) {
                $bundle[$key][$endpoint] = $this->getStore($key, $endpoint)->assertOk()->json();
            }
            $bundle[$key]['empty'] = $this->collection('GET', $key, 'collections', $token)->assertOk()->json();
            $this->collection('PUT', $key, 'cart', $token, ['listing_id' => 1, 'quantity' => 2])->assertOk();
            $bundle[$key]['saved'] = $this->collection('PUT', $key, 'favorites', $token, ['listing_id' => 1, 'is_favorite' => true])->assertOk()->json();
        }
        if (getenv('RETAIL_PHASE8_COLLECTION_EXPORT') === '1') {
            file_put_contents(base_path('.phase8/collections-contract.json'), json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }
        $this->assertStringNotContainsString('token', json_encode($bundle));
    }
}
