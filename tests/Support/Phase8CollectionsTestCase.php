<?php

namespace Tests\Support;

use App\Tenancy\TenantConnectionManager;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

abstract class Phase8CollectionsTestCase extends Phase8CustomerTestCase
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
                foreach (['2026_10_07_000001_create_online_store_favorites_table.php', '2026_11_22_000002_create_online_store_customer_cart_lines.php', '2026_11_23_000004_create_storefront_cart_merge_receipts.php'] as $file) {
                    (require base_path('database/migrations/'.$file))->up();
                }
            } finally {
                DB::purge($context->connectionName());
                $context->clear();
                DB::setDefaultConnection('mysql');
            }
        }
    }

    protected function collection(string $method, string $shop, string $resource, ?string $token, array $body = [])
    {
        $this->flushHeaders();

        return $this->json($method, '/api/platform/customer/stores/store-'.$shop.'/'.$resource, $body,
            ['X-Store-ID' => $this->stores[$shop]->id, ...($token ? ['Authorization' => 'Bearer '.$token] : [])]);
    }
}
