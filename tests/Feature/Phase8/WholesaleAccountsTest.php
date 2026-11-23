<?php

namespace Tests\Feature\Phase8;

use App\Services\Storefront\CustomerAccountContext;
use App\Tenancy\TenantConnectionManager;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Phase8OrdersTestCase;
use Tests\Support\Phase8ProfileSchema;

class WholesaleAccountsTest extends Phase8OrdersTestCase
{
    public function test_login_only_store_exposes_bootstrap_metadata_but_requires_customer_auth_for_catalog_categories_and_information(): void
    {
        $token = $this->ready();
        config()->set('platform.storefront_wholesale_enabled', false);
        config()->set('platform.storefront_information_enabled', true);
        $this->anchors['a']->exec('UPDATE online_store_settings SET guest_browsing_enabled=0');
        $this->flushHeaders();
        $bootstrap = $this->getStore('a', 'bootstrap')->assertOk()->assertJsonPath('capabilities.guest_browsing', false)->assertJsonPath('capabilities.customer_auth', true)->assertJsonPath('capabilities.account_catalog', true);
        foreach (['catalog', 'categories', 'information'] as $resource) {
            $this->flushHeaders();
            $this->getStore('a', $resource)->assertForbidden();
            $this->roleCall('GET', 'a', $resource, $token)->assertOk()->assertJsonPath('account_role', 'customer')->assertJsonPath('price_context', 'retail');
        }
        $this->roleCall('GET', 'a', 'catalog', null)->assertUnauthorized();
        $this->roleCall('GET', 'a', 'catalog', $token, 'seller')->assertUnauthorized();
        $this->anchors['a']->exec('UPDATE online_store_settings SET maintenance_mode=1');
        $this->flushHeaders();
        $this->getStore('a', 'bootstrap')->assertForbidden();
        $this->roleCall('GET', 'a', 'catalog', $token)->assertForbidden();
    }

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('platform.storefront_wholesale_enabled', true);
        config()->set('platform.storefront_profile_enabled', true);
        foreach ($this->stores as $key => $store) {
            Phase8ProfileSchema::create($this->anchors[$key]);
            $context = app(TenantContext::class);
            $context->activateOperation($store);
            app(TenantConnectionManager::class)->connect($context);
            try {
                (require base_path('database/migrations/2026_11_22_000005_create_online_store_customer_address_requests.php'))->up();
            } finally {
                DB::purge($context->connectionName());
                $context->clear();
                DB::setDefaultConnection('mysql');
            }
        }
    }

    private function dual(string $shop = 'a'): string
    {
        $token = $this->ready($shop);
        $this->anchors[$shop]->exec('INSERT INTO sellers(id,is_canceled) VALUES(1,0)');
        $this->anchors[$shop]->exec("INSERT INTO online_store_account_links(user_id,seller_id,role,status,verified_at) VALUES(1,1,'seller','active','2026-11-23')");

        return $token;
    }

    private function roleCall(string $method, string $shop, string $resource, ?string $token, string $role = 'customer', array $body = [])
    {
        $this->flushHeaders();

        return $this->json($method, '/api/platform/customer/stores/store-'.$shop.'/'.$resource, $body,
            ['X-Store-ID' => $this->stores[$shop]->id, 'X-Store-Account-Role' => $role, ...($token ? ['Authorization' => 'Bearer '.$token] : [])]);
    }

    public function test_private_selected_prices_and_filters_do_not_leak_into_the_guest_or_other_role(): void
    {
        $token = $this->dual();
        $this->roleCall('GET', 'a', 'me', $token, 'seller')->assertOk()->assertJsonPath('account_role', 'seller')->assertJsonPath('user.account_roles', ['customer', 'seller']);
        $this->roleCall('GET', 'a', 'catalog?minPrice=10&maxPrice=20', $token, 'seller')->assertOk()
            ->assertJsonPath('price_context', 'wholesale')->assertJsonPath('rows.0.normailPrice', 13)->assertJsonMissingPath('rows.0.wholesalePrice');
        $this->roleCall('GET', 'a', 'catalog?minPrice=10&maxPrice=20', $token)->assertOk()->assertJsonCount(0, 'rows');
        $this->roleCall('GET', 'a', 'products/1', $token)->assertOk()->assertJsonPath('item.normailPrice', 100)->assertJsonPath('item.price_context', 'retail');
        $this->roleCall('GET', 'a', 'products/1', $token, 'seller')->assertOk()->assertJsonPath('item.normailPrice', 13)->assertJsonPath('item.price_context', 'wholesale');
        $this->assertSame('retail', app(CustomerAccountContext::class)->priceContext());
        $this->flushHeaders();
        $this->getStore('a', 'catalog')->assertOk()->assertJsonPath('rows.0.normailPrice', 100)->assertJsonPath('rows.0.price_context', 'retail');
    }

    public function test_wholesale_cart_quote_and_real_order_use_the_verified_seller_and_preserve_role_ownership(): void
    {
        $token = $this->dual();
        $this->roleCall('GET', 'a', 'collections', $token, 'seller')->assertOk()->assertJsonPath('cart.0.unit_price', 13)->assertJsonPath('totals.subtotal', 26);
        $quote = $this->roleCall('POST', 'a', 'checkout/quote', $token, 'seller', ['city_id' => 1, 'address' => 'Synthetic street'])->assertOk()
            ->assertJsonPath('quote.subtotal', 26)->assertJsonPath('quote.total', 46)->json('quote.id');
        $id = $this->roleCall('POST', 'a', 'checkout/confirm', $token, 'seller', ['quote_id' => $quote])->assertCreated()->assertJsonPath('order.total', 46)->json('order.id');
        $this->assertSame('seller', $this->anchors['a']->query('SELECT partner_type FROM sales_orders')->fetchColumn());
        $this->roleCall('GET', 'a', 'orders', $token, 'seller')->assertOk()->assertJsonPath('orders.0.id', $id);
        $this->roleCall('GET', 'a', 'orders', $token)->assertOk()->assertJsonCount(0, 'orders');
        $this->roleCall('GET', 'a', 'orders/'.$id, $token)->assertNotFound();
        $this->roleCall('POST', 'a', 'checkout/confirm', $token, 'seller', ['quote_id' => $quote])->assertOk()->assertJsonPath('replayed', true);
    }

    public function test_role_changes_cannot_reprice_a_previous_review_and_unverified_roles_are_rejected(): void
    {
        $token = $this->dual();
        $quote = $this->roleCall('POST', 'a', 'checkout/quote', $token, 'seller', ['city_id' => 1, 'address' => 'Synthetic street'])->assertOk()->json('quote.id');
        $this->roleCall('POST', 'a', 'checkout/confirm', $token, 'customer', ['quote_id' => $quote])->assertStatus(409);
        $this->anchors['a']->exec("UPDATE online_store_account_links SET status='pending' WHERE role='seller'");
        $this->roleCall('GET', 'a', 'catalog', $token, 'seller')->assertUnauthorized();
        $this->roleCall('POST', 'a', 'checkout/quote', $token, 'customer', ['city_id' => 1, 'address' => 'Synthetic street', 'account_role' => 'seller'])->assertUnprocessable();
        $this->roleCall('GET', 'a', 'catalog', null, 'seller')->assertUnauthorized();
        $this->assertSame(0, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM sales_orders')->fetchColumn());
    }

    public function test_seller_only_accounts_work_when_enabled_and_cross_store_or_disabled_access_fails_closed(): void
    {
        $token = $this->dual();
        $this->anchors['a']->exec("UPDATE online_store_account_links SET status='blocked' WHERE role='customer'");
        $this->callStore('a', 'login', ['email' => 'customer@example.test', 'password' => 'sample-password'])->assertOk()->assertJsonPath('user.account_roles', ['seller']);
        $this->roleCall('GET', 'a', 'catalog', $token, 'seller')->assertOk();
        $this->roleCall('GET', 'b', 'catalog', $token, 'seller')->assertUnauthorized();
        config()->set('platform.storefront_wholesale_enabled', false);
        $this->roleCall('GET', 'a', 'catalog', $token, 'seller')->assertStatus(503);
        $this->callStore('a', 'login', ['email' => 'customer@example.test', 'password' => 'sample-password'])->assertUnauthorized();
    }

    public function test_saved_addresses_and_creation_retries_are_bound_to_the_selected_party(): void
    {
        $token = $this->dual();
        $body = ['label' => 'Synthetic', 'city_id' => 1, 'street_address' => 'Synthetic street', 'phone' => null, 'is_default' => true, 'client_request_id' => (string) Str::uuid()];
        $retail = $this->roleCall('POST', 'a', 'addresses', $token, 'customer', $body)->assertCreated()->json('address_id');
        $this->roleCall('GET', 'a', 'profile', $token, 'seller')->assertOk()->assertJsonCount(0,'addresses');
        $this->roleCall('POST','a','addresses',$token,'seller',$body)->assertStatus(409);
        $body['client_request_id'] = (string) Str::uuid();
        $wholesale = $this->roleCall('POST','a','addresses',$token,'seller',$body)->assertCreated()->json('address_id');
        $this->assertNotSame($retail,$wholesale);
        $this->roleCall('GET','a','profile',$token)->assertOk()->assertJsonPath('addresses.0.id',$retail)->assertJsonCount(1,'addresses');
        $this->roleCall('POST','a','checkout/quote',$token,'seller',['address_id' => $retail])->assertNotFound();
    }
}
