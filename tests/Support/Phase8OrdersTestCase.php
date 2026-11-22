<?php

namespace Tests\Support;

use App\Services\SalesOrderNotificationService;
use App\Tenancy\TenantConnectionManager;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Mockery;

abstract class Phase8OrdersTestCase extends Phase8CollectionsTestCase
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

    protected function orderCall(string $method, string $shop, string $resource, ?string $token, array $body = [])
    {
        return $this->collection($method, $shop, $resource, $token, $body);
    }

    protected function ready(string $shop = 'a'): string
    {
        $this->create($shop);
        $token = $this->login($shop);
        $this->collection('PUT', $shop, 'cart', $token, ['listing_id' => 1, 'quantity' => 2])->assertOk();

        return $token;
    }

    protected function quote(string $token, string $shop = 'a')
    {
        return $this->orderCall('POST', $shop, 'checkout/quote', $token, ['city_id' => 1, 'address' => 'Synthetic street 12'])->assertOk();
    }
}
