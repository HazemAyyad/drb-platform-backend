<?php

namespace Tests\Support;

use App\Models\Platform\StoreBranding;
use App\Tenancy\TenantConnectionManager;
use App\Tenancy\TenantContext;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PDO;

abstract class Phase8StorefrontTestCase extends Phase8MemoryTestCase
{
    protected array $anchors = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config()->set('platform.storefront_read_enabled', true);
        $this->withServerVariables(['REMOTE_ADDR' => '198.19.'.random_int(0, 250).'.'.random_int(1, 250)]);
        foreach ($this->stores as $key => $store) {
            $uri = 'file:phase8b_'.str_replace('-', '', $store->id).'?mode=memory&cache=shared';
            $anchor = new PDO('sqlite:'.$uri);
            $anchor->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            Phase8CatalogSchema::create($anchor, $key === 'a' ? 'Store A product' : 'Store B product', $store->id);
            foreach ($anchor->query('PRAGMA database_list')->fetchAll(PDO::FETCH_ASSOC) as $database) {
                $this->assertSame('', $database['file']);
            }
            $this->anchors[$key] = $anchor;
            $store->forceFill(['database_name' => $uri, 'connection_config' => ['driver' => 'sqlite', 'database' => $uri]])->save();
            StoreBranding::create(['store_id' => $store->id, 'display_name' => $key === 'a' ? 'Doctor Bike' : 'متجر B',
                'customized' => $key !== 'a', 'primary_color' => '#00796B', 'secondary_color' => '#172B4D']);
        }
        // Every new connection to the same named memory DB needs the SQL dialect
        // helpers, while data stays in the anchored PDO above. Never a disk DB.
        $this->app['events']->listen(ConnectionEstablished::class, function ($event) {
            if ($event->connection->getName() !== 'platform') {
                $pdo = $event->connection->getPdo();
                $pdo->sqliteCreateFunction('GREATEST', fn (...$args) => in_array(null, $args, true) ? null : max($args));
                $pdo->sqliteCreateFunction('LEAST', fn (...$args) => in_array(null, $args, true) ? null : min($args));
                $pdo->sqliteCreateFunction('CHAR_LENGTH', fn ($value) => mb_strlen((string) $value));
                $pdo->sqliteCreateFunction('JSON_UNQUOTE', fn ($value) => $value);
                $pdo->sqliteCreateFunction('JSON_TYPE', fn ($value) => is_string($value) ? 'STRING' : (is_numeric($value) ? 'INTEGER' : null));
            }
        });
        foreach ($this->stores as $store) {
            $context = app(TenantContext::class);
            $context->activateOperation($store);
            app(TenantConnectionManager::class)->connect($context);
            try {
                (require base_path('database/migrations/2026_11_23_000003_add_minimum_sale_quantity_to_store_listings.php'))->up();
                (require base_path('database/migrations/2026_11_23_000005_add_storefront_sale_policy.php'))->up();
            } finally {
                DB::purge($context->connectionName());
                $context->clear();
                DB::setDefaultConnection('mysql');
            }
        }
    }

    protected function allowedRamConnections(): array
    {
        return ['platform', ...array_map(fn ($store) => 'tenant_'.str_replace('-', '', $store->id), $this->stores)];
    }

    protected function getStore(string $key, string $endpoint)
    {
        return $this->withHeader('X-Store-ID', $this->stores[$key]->id)->getJson('/api/platform/public/stores/store-'.$key.'/'.$endpoint);
    }
}
