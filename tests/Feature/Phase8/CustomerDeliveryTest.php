<?php

namespace Tests\Feature\Phase8;

use App\Services\ShiplyService;
use App\Tenancy\TenantConnectionManager;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mockery;
use Tests\Support\Phase8OrdersTestCase;
use Tests\Support\Phase8ProfileSchema;

class CustomerDeliveryTest extends Phase8OrdersTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('platform.storefront_shipping_enabled', true);
        config()->set('platform.storefront_profile_enabled', true);
        $carrier = Mockery::mock(ShiplyService::class);
        $carrier->shouldNotReceive('calculateDeliveryCost');
        $carrier->shouldNotReceive('createParcel');
        $this->app->instance(ShiplyService::class, $carrier);
        foreach ($this->stores as $key => $store) {
            $db = $this->anchors[$key];
            Phase8ProfileSchema::create($db);
            $db->exec('CREATE TABLE app_settings(id INTEGER PRIMARY KEY, key TEXT UNIQUE, value TEXT,created_at TEXT,updated_at TEXT)');
            $mode = $key === 'a' ? 'test' : 'live';
            $db->exec("INSERT INTO app_settings(key,value) VALUES('shiply_mode','{$mode}')");
            $db->exec('CREATE TABLE sales_order_deliveries(id INTEGER PRIMARY KEY,sales_order_id INTEGER,delivery_company_name TEXT,tracking_number TEXT,handed_over_at TEXT,delivered_at TEXT)');
            $context = app(TenantContext::class);
            $context->activateOperation($store);
            app(TenantConnectionManager::class)->connect($context);
            try {
                (require base_path('database/migrations/2026_06_17_140000_add_shiply_integration_tables.php'))->up();
                (require base_path('database/migrations/2026_06_18_100000_create_sales_order_shiply_events_table.php'))->up();
                (require base_path('database/migrations/2026_11_22_000005_create_online_store_customer_address_requests.php'))->up();
                $migration = require base_path('database/migrations/2026_11_23_000007_add_partner_address_shiply_mode.php');
                $migration->down();
                $migration->up();
            } finally {
                DB::purge($context->connectionName());
                $context->clear();
                DB::setDefaultConnection('mysql');
            }
            $db->exec("UPDATE cities SET shiply_area_code='501'");
            $db->exec("INSERT INTO shiply_cities(shiply_id,name,mode) VALUES(501,'Synthetic {$key} city','{$mode}'),(502,'Other city','{$mode}')");
            $db->exec("INSERT INTO shiply_villages(shiply_id,shiply_city_id,name,mode,is_closed,deleted_at_remote) VALUES(601,501,'Synthetic {$key} village','{$mode}',0,NULL),(602,501,'Closed','{$mode}',1,NULL),(603,502,'Other city','{$mode}',0,NULL),(604,501,'Deleted','{$mode}',0,'2026-11-23')");
        }
    }

    private function deliveryQuote(string $token, string $shop = 'a', array $changes = [])
    {
        return $this->orderCall('POST', $shop, 'checkout/quote', $token, array_replace(['city_id' => 1, 'address' => 'Synthetic street', 'shiply_city_id' => 501, 'shiply_village_id' => 601], $changes));
    }

    public function test_options_villages_and_authoritative_quote_are_tenant_local_even_with_poisoned_legacy_cache(): void
    {
        Cache::put('app_setting:shiply_mode', 'invalid-global-mode', 300);
        foreach (['a', 'b'] as $shop) {
            $token = $this->ready($shop);
            $this->orderCall('GET', $shop, 'checkout/options', $token)->assertOk()->assertJsonPath('cities.0.shiply_city_id', 501)->assertJsonPath('cities.0.requires_village', true);
            $this->orderCall('GET', $shop, 'checkout/cities/1/villages', $token)->assertOk()->assertJsonCount(1, 'villages')->assertJsonPath('villages.0.name', "Synthetic {$shop} village");
            $quote = $this->deliveryQuote($token, $shop)->assertOk()->assertJsonPath('quote.delivery_fee', 20)->assertJsonPath('quote.shipping.shiply_village_name', "Synthetic {$shop} village")->json('quote.id');
            $this->orderCall('POST', $shop, 'checkout/confirm', $token, ['quote_id' => $quote])->assertCreated()->assertJsonPath('order.shiply_village_name', "Synthetic {$shop} village");
            $this->assertSame(601, (int) $this->anchors[$shop]->query('SELECT shiply_village_id FROM sales_orders')->fetchColumn());
        }
    }

    public function test_mismatched_closed_retired_and_missing_destinations_cannot_create_or_silently_change_an_order(): void
    {
        $token = $this->ready();
        foreach ([['shiply_city_id' => 502], ['shiply_village_id' => 602], ['shiply_village_id' => 603], ['shiply_village_id' => 604], ['shiply_village_id' => null], ['shiply_city_id' => null, 'shiply_village_id' => null], ['delivery_fee' => 0]] as $bad) {
            $this->deliveryQuote($token, 'a', $bad)->assertUnprocessable();
        }
        $quote = $this->deliveryQuote($token)->assertOk()->json('quote.id');
        $this->anchors['a']->exec('UPDATE shiply_villages SET is_closed=1 WHERE shiply_id=601');
        $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $quote])->assertUnprocessable();
        $this->assertSame(0, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM sales_orders')->fetchColumn());
    }

    public function test_saved_village_address_keeps_owner_revision_and_cannot_accept_client_location_overrides(): void
    {
        $token = $this->ready();
        $address = $this->collection('POST', 'a', 'addresses', $token, ['label' => 'Synthetic home', 'city_id' => 1, 'shiply_city_id' => 501, 'shiply_village_id' => 601, 'street_address' => 'Synthetic street', 'phone' => null, 'is_default' => true, 'client_request_id' => (string) Str::uuid()])
            ->assertCreated()->assertJsonPath('addresses.0.usable_for_checkout', true)->json('address_id');
        $this->orderCall('POST', 'a', 'checkout/quote', $token, ['address_id' => $address, 'shiply_village_id' => 603])->assertUnprocessable();
        $quote = $this->orderCall('POST', 'a', 'checkout/quote', $token, ['address_id' => $address])->assertOk()->assertJsonPath('quote.shipping.shiply_village_id', 601)->json('quote.id');
        $this->anchors['a']->exec('UPDATE shiply_villages SET is_closed=1 WHERE shiply_id=601');
        $this->collection('GET', 'a', 'profile', $token)->assertOk()->assertJsonPath('addresses.0.usable_for_checkout', false);
        $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $quote])->assertStatus(409);
    }

    public function test_tracking_reports_only_owned_current_parcel_events_and_never_confuses_order_history_with_carrier_updates(): void
    {
        $token = $this->ready();
        $quote = $this->deliveryQuote($token)->assertOk()->json('quote.id');
        $id = $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $quote])->assertCreated()->assertJsonPath('order.tracking.state', 'awaiting_dispatch')->json('order.id');
        $db = $this->anchors['a'];
        $db->exec("INSERT INTO sales_order_deliveries(id,sales_order_id,shiply_parcel_code,shiply_mode,delivery_company_name) VALUES(1,{$id},'A-PARCEL','test','Shiply')");
        $this->orderCall('GET', 'a', 'orders/'.$id, $token)->assertOk()->assertJsonPath('order.tracking.state', 'awaiting_updates')->assertJsonCount(0, 'order.tracking.events');
        $db->exec("INSERT INTO sales_order_shiply_events(sales_order_id,parcel_code,parcel_status_id,shiply_mode,note,occurred_at) VALUES({$id},'A-PARCEL',3,'test','INTERNAL STAFF NOTE','2026-11-23 10:00:00'),({$id},'OLD-PARCEL',6,'test','old parcel','2026-11-23 11:00:00'),({$id},'A-PARCEL',6,'live','wrong mode','2026-11-23 12:00:00')");
        $this->orderCall('GET', 'a', 'orders/'.$id, $token)->assertOk()->assertJsonPath('order.tracking.state', 'in_transit')->assertJsonPath('order.tracking.current_status', 'on_the_way')->assertJsonCount(1, 'order.tracking.events')->assertDontSee('INTERNAL STAFF NOTE');
        $b = $this->ready('b');
        $this->orderCall('GET', 'b', 'orders/'.$id, $b)->assertNotFound();
        config()->set('platform.storefront_shipping_enabled', false);
        $this->orderCall('GET', 'a', 'orders/'.$id, $token)->assertOk()->assertJsonPath('order.tracking', null);
    }

    public function test_carrier_mode_change_requires_address_review_and_never_reuses_a_quote_in_another_mode(): void
    {
        $token = $this->ready();
        $address = $this->collection('POST', 'a', 'addresses', $token, ['label' => 'Home', 'city_id' => 1, 'shiply_city_id' => 501, 'shiply_village_id' => 601, 'street_address' => 'Synthetic street', 'phone' => null, 'is_default' => true, 'client_request_id' => (string) Str::uuid()])->assertCreated()->assertJsonPath('addresses.0.shiply_mode', 'test')->json('address_id');
        $quote = $this->deliveryQuote($token)->assertOk()->json('quote.id');
        $db = $this->anchors['a'];
        $db->exec("INSERT INTO shiply_cities(shiply_id,name,mode) VALUES(501,'Synthetic a city','live')");
        $db->exec("INSERT INTO shiply_villages(shiply_id,shiply_city_id,name,mode,is_closed) VALUES(601,501,'Synthetic a village','live',0)");
        $db->exec("UPDATE app_settings SET value='live' WHERE key='shiply_mode'");
        $this->collection('GET', 'a', 'profile', $token)->assertOk()->assertJsonPath('addresses.0.usable_for_checkout', false);
        $this->orderCall('POST', 'a', 'checkout/quote', $token, ['address_id' => $address])->assertNotFound();
        $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $quote])->assertStatus(409);
        $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM sales_orders')->fetchColumn());
    }

    public function test_location_reads_obey_merchant_shipping_flags_and_remain_available_to_profile_without_checkout(): void
    {
        $token = $this->ready();
        config()->set('platform.storefront_orders_enabled', false);
        config()->set('platform.storefront_checkout_enabled', false);
        $this->orderCall('GET', 'a', 'checkout/cities/1/villages', $token)->assertOk();
        config()->set('platform.storefront_shipping_enabled', false);
        $this->orderCall('GET', 'a', 'checkout/cities/1/villages', $token)->assertStatus(503);
        config()->set('platform.storefront_shipping_enabled', true);
        $this->anchors['a']->exec("INSERT INTO app_settings(key,value) VALUES('shiply_enabled','0')");
        $this->orderCall('GET', 'a', 'checkout/cities/1/villages', $token)->assertNotFound();
    }

    public function test_order_filters_use_the_original_current_completed_and_canceled_groups_and_keep_ownership(): void
    {
        $token = $this->ready();
        $quote = $this->deliveryQuote($token)->assertOk()->json('quote.id');
        $this->orderCall('POST', 'a', 'checkout/confirm', $token, ['quote_id' => $quote])->assertCreated();
        foreach (['unconfirmed' => 'current', 'partial_return' => 'current', 'delivered' => 'completed', 'archived' => 'completed', 'canceled' => 'canceled'] as $status => $filter) {
            $this->anchors['a']->exec("UPDATE sales_orders SET status='{$status}'");
            foreach (['current', 'completed', 'canceled'] as $requested) {
                $this->orderCall('GET', 'a', 'orders', $token, ['filter' => $requested])->assertOk()->assertJsonCount($filter === $requested ? 1 : 0, 'orders')->assertJsonPath('filter', $requested);
            }
        }
        $this->orderCall('GET', 'a', 'orders', $token, ['filter' => 'arbitrary'])->assertUnprocessable();
    }

    public function test_export_synthetic_delivery_contract_without_credentials(): void
    {
        $bundle = ['schema' => 1, 'synthetic' => true];
        foreach (['a', 'b'] as $shop) {
            $token = $this->ready($shop);
            $bundle[$shop]['bootstrap'] = $this->getStore($shop, 'bootstrap')->assertOk()->json();
            $bundle[$shop]['user'] = $this->callStore($shop, 'me', [], $token)->assertOk()->json('user');
            $bundle[$shop]['options'] = $this->orderCall('GET', $shop, 'checkout/options', $token)->assertOk()->json();
            $bundle[$shop]['villages'] = $this->orderCall('GET', $shop, 'checkout/cities/1/villages', $token)->assertOk()->json();
            $bundle[$shop]['address_created'] = $this->collection('POST', $shop, 'addresses', $token, ['label' => 'Synthetic home', 'city_id' => 1, 'shiply_city_id' => 501, 'shiply_village_id' => 601, 'street_address' => 'Synthetic street', 'phone' => null, 'is_default' => true, 'client_request_id' => (string) Str::uuid()])->assertCreated()->json();
            $bundle[$shop]['profile'] = $this->collection('GET', $shop, 'profile', $token)->assertOk()->json();
            $quote = $this->deliveryQuote($token, $shop)->assertOk();
            $bundle[$shop]['quote'] = $quote->json();
            $created = $this->orderCall('POST', $shop, 'checkout/confirm', $token, ['quote_id' => $quote->json('quote.id')])->assertCreated();
            $bundle[$shop]['confirmed'] = $created->json();
            $id = $created->json('order.id');
            $mode = $shop === 'a' ? 'test' : 'live';
            $this->anchors[$shop]->exec("INSERT INTO sales_order_deliveries(sales_order_id,shiply_parcel_code,shiply_mode,delivery_company_name) VALUES({$id},'SYNTHETIC-{$shop}','{$mode}','Shiply')");
            $this->anchors[$shop]->exec("INSERT INTO sales_order_shiply_events(sales_order_id,parcel_code,parcel_status_id,shiply_mode,note,occurred_at) VALUES({$id},'SYNTHETIC-{$shop}',3,'{$mode}','DO NOT EXPORT STAFF NOTE','2026-11-23 10:00:00')");
            $bundle[$shop]['detail'] = $this->orderCall('GET',$shop,'orders/'.$id,$token)->assertOk()->json();
            $bundle[$shop]['current'] = $this->orderCall('GET',$shop,'orders',$token,['filter' => 'current'])->assertOk()->json();
        }
        $json = json_encode($bundle,JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
        $this->assertStringNotContainsString('rsc_',$json);
        $this->assertStringNotContainsString('DO NOT EXPORT STAFF NOTE',$json);
        if (getenv('RETAIL_PHASE8_SHIPPING_EXPORT') === '1') {
            file_put_contents(base_path('.phase8/shipping-contract.json'),$json);
        }
    }
}
