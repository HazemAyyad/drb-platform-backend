<?php

namespace Tests\Feature\Phase8;

use App\Models\Platform\StoreBranding;
use App\Services\Storefront\PublicStoreRead;
use App\Tenancy\TenantContext;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PDO;
use Tests\Support\Phase8CatalogSchema;
use Tests\Support\Phase8MemoryTestCase;

class StorefrontReadTest extends Phase8MemoryTestCase
{
    private array $anchors = [];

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
    }

    protected function allowedRamConnections(): array
    {
        return ['platform', ...array_map(fn ($store) => 'tenant_'.str_replace('-', '', $store->id), $this->stores)];
    }

    private function getStore(string $key, string $endpoint)
    {
        return $this->withHeader('X-Store-ID', $this->stores[$key]->id)->getJson('/api/platform/public/stores/store-'.$key.'/'.$endpoint);
    }

    public function test_bootstrap_and_catalog_use_the_resolved_store_and_keep_public_data_public(): void
    {
        $this->getStore('a', 'bootstrap')->assertOk()->assertJsonPath('store.id', $this->stores['a']->id)
            ->assertJsonPath('branding.customized', false)->assertJsonPath('capabilities.checkout', false);
        $response = $this->getStore('a', 'catalog')->assertOk()->assertJsonPath('rows.0.nameAr', 'Store A product')
            ->assertJsonPath('rows.0.normailPrice', 100)->assertJsonPath('paginationInfo.totalRowsCount', 1);
        $this->assertArrayNotHasKey('wholesalePrice', $response->json('rows.0'));
        $this->assertArrayNotHasKey('storePrices', $response->json('rows.0'));
        $this->getStore('b', 'catalog')->assertOk()->assertJsonPath('rows.0.productId', 1)
            ->assertJsonPath('rows.0.nameAr', 'Store B product')->assertJsonPath('rows.0.normailPrice', 220);
        $this->getStore('a', 'categories')->assertOk()->assertJsonPath('categories.0.id', 1);
        $this->assertFalse(app(TenantContext::class)->active());
        $this->assertSame('mysql', DB::getDefaultConnection());
        $this->assertSame(['platform'], array_keys(DB::getConnections()));
    }

    public function test_wrong_or_missing_identity_and_bearer_are_rejected_before_tenant_access(): void
    {
        $before = count(array_filter($this->queries, fn ($query) => $query['connection'] !== 'platform'));
        $this->getJson('/api/platform/public/stores/store-a/catalog')->assertForbidden();
        $this->withHeader('X-Store-ID', $this->stores['b']->id)->getJson('/api/platform/public/stores/store-a/catalog')->assertForbidden();
        $this->getStore('a', 'catalog?store_id='.$this->stores['b']->id)->assertForbidden();
        $this->getStore('a', 'catalog?organization_id=wrong')->assertForbidden();
        $this->withHeader('Authorization', 'Bearer '.$this->tokens['a'])->getStore('a', 'bootstrap')->assertUnauthorized();
        $this->assertCount($before, array_filter($this->queries, fn ($query) => $query['connection'] !== 'platform'));
    }

    public function test_flag_subscription_store_and_organization_fail_closed(): void
    {
        config()->set('platform.storefront_read_enabled', false);
        $this->getStore('a', 'bootstrap')->assertStatus(503);
        config()->set('platform.storefront_read_enabled', true);
        $store = $this->stores['a'];
        $store->forceFill(['status' => 'suspended'])->save();
        $this->getStore('a', 'bootstrap')->assertForbidden();
        $store->forceFill(['status' => 'active'])->save();
        $store->subscriptions()->update(['status' => 'expired']);
        $this->getStore('a', 'bootstrap')->assertForbidden();
        $store->subscriptions()->update(['status' => 'active']);
        $store->organization->update(['status' => 'suspended']);
        $this->getStore('a', 'bootstrap')->assertForbidden();
        $this->assertFalse(app(TenantContext::class)->active());
        $this->assertSame(['platform'], array_keys(DB::getConnections()));
    }

    public function test_settings_gate_is_read_only_and_recovers_for_the_other_store(): void
    {
        foreach (['maintenance_mode=1', 'maintenance_mode=0, store_enabled=0', 'store_enabled=1, guest_browsing_enabled=0'] as $sql) {
            $this->anchors['a']->exec('UPDATE online_store_settings SET '.$sql);
            $this->getStore('a', 'catalog')->assertForbidden();
            $this->getStore('b', 'catalog')->assertOk()->assertJsonPath('rows.0.nameAr', 'Store B product');
        }
        $this->anchors['a']->exec('DELETE FROM online_store_settings');
        $this->getStore('a', 'bootstrap')->assertStatus(503);
        $this->assertSame(0, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM online_store_settings')->fetchColumn());
    }

    public function test_catalog_eligibility_search_pagination_and_reservations_use_existing_rules(): void
    {
        $db = $this->anchors['a'];
        $db->exec("INSERT INTO sales_orders VALUES(1,1,'unconfirmed')");
        $db->exec('INSERT INTO sales_order_items VALUES(1,1,1,NULL,0,0,2,0)');
        $this->getStore('a', 'catalog?q=Store%20A&category_id=1&per_page=1')->assertOk()->assertJsonPath('rows.0.stock', 5);
        $this->getStore('a', 'catalog?page=2&per_page=1')->assertOk()->assertJsonCount(0, 'rows')->assertJsonPath('paginationInfo.page', 2);
        $this->getStore('a', 'catalog?q=absent')->assertOk()->assertJsonCount(0, 'rows');
        $this->getStore('a', 'catalog?category_id=99')->assertOk()->assertJsonCount(0, 'rows');
        foreach ([['online_store_listings', "status='draft'", "status='published'"],
            ['products', 'is_sale_blocked=1', 'is_sale_blocked=0'],
            ['online_store_categories', 'is_active=0', 'is_active=1'],
            ['online_store_media_presentations', 'is_visible=0', 'is_visible=1']] as [$table, $off, $on]) {
            $db->exec('UPDATE '.$table.' SET '.$off);
            $this->getStore('a', 'catalog')->assertOk()->assertJsonCount(0, 'rows');
            $db->exec('UPDATE '.$table.' SET '.$on);
        }
        $this->assertSame(0, (int) $db->query('SELECT view_count FROM online_store_listings')->fetchColumn());
    }

    public function test_promotions_and_variants_expose_retail_only(): void
    {
        $db = $this->anchors['a'];
        $db->exec("INSERT INTO online_store_promotions(id,name,is_active,applies_to,scope,discount_type,discount_value,priority) VALUES(1,'test sale',1,'retail','global','percentage',10,1)");
        $this->getStore('a', 'catalog')->assertOk()->assertJsonPath('rows.0.normailPrice', 90)->assertJsonPath('rows.0.oldPrice', 100);
        $db->exec('UPDATE products SET normailPrice=0');
        $db->exec("INSERT INTO sizes(id,itemId,size) VALUES(1,1,'M')");
        $db->exec("INSERT INTO size_colors(id,sizeId,colorAr,normailPrice,wholesalePrice,stock) VALUES(1,1,'Black',50,12,3)");
        $response = $this->getStore('a', 'catalog')->assertOk()->assertJsonPath('rows.0.itemSizes.0.itemSizeColor.0.normailPrice', 45)
            ->assertJsonPath('rows.0.stock', 3);
        $this->assertArrayNotHasKey('wholesalePrice', $response->json('rows.0.itemSizes.0.itemSizeColor.0'));
    }

    public function test_sql_and_raw_pdo_writes_are_blocked_and_cleanup_survives_exceptions(): void
    {
        $request = Request::create('/', 'GET', [], [], [], ['HTTP_X_STORE_ID' => $this->stores['a']->id]);
        foreach ([fn () => DB::table('products')->update(['stock' => 999]),
            fn () => DB::connection()->getPdo()->exec('UPDATE products SET stock=999')] as $write) {
            try {
                app(PublicStoreRead::class)->run($request, 'store-a', $write);
                $this->fail('Public catalog writes must fail.');
            } catch (\LogicException|\PDOException $expected) {
                $this->assertFalse(app(TenantContext::class)->active());
                $this->assertSame('mysql', DB::getDefaultConnection());
                $this->assertSame(['platform'], array_keys(DB::getConnections()));
            }
        }
        $this->assertSame(7, (int) $this->anchors['a']->query('SELECT stock FROM products')->fetchColumn());
        $this->getStore('b', 'catalog')->assertOk()->assertJsonPath('rows.0.normailPrice', 220);
    }

    public function test_media_cannot_use_a_different_tenant_or_legacy_path_and_legacy_apis_stay_closed(): void
    {
        $this->anchors['a']->exec("UPDATE online_store_media_presentations SET store_media_path='tenants/{$this->stores['b']->id}/public/private.jpg'");
        $this->getStore('a', 'catalog')->assertOk()->assertJsonCount(0, 'rows.0.normalImagesItems');
        $this->getStore('a', 'media/../private.jpg')->assertNotFound();
        $this->getStore('a', 'media/file.txt')->assertNotFound();
        $this->getJson('/api/store/home')->assertStatus(503);
    }

    public function test_exported_contract_contains_only_synthetic_public_responses(): void
    {
        $bundle = ['synthetic' => true, 'schema' => 1];
        foreach (['a', 'b'] as $key) {
            foreach (['bootstrap', 'catalog', 'categories'] as $endpoint) {
                $bundle[$key][$endpoint] = $this->getStore($key, $endpoint)->assertOk()->json();
            }
        }
        // Public JSON contract only: never a database file or a data dump.
        if (getenv('RETAIL_PHASE8_CATALOG_EXPORT') === '1') {
            file_put_contents(base_path('.phase8/catalog-contract.json'), json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }
        $this->assertSame('Store A product', $bundle['a']['catalog']['rows'][0]['nameAr']);
    }

    public function test_media_reads_only_the_selected_store_public_directory_without_creating_paths(): void
    {
        $base = base_path('.phase8/media-fixture-'.$this->stores['a']->id);
        $directory = $base.'/tenants/'.$this->stores['a']->id.'/public';
        mkdir($directory, 0777, true);
        $file = $directory.'/pixel.png';
        file_put_contents($file, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aD1sAAAAASUVORK5CYII='));
        config()->set('tenant_operations.files_root', $base);
        try {
            $this->getStore('a', 'media/pixel.png?store_id='.$this->stores['a']->id)->assertOk()
                ->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
            $this->getStore('b', 'media/pixel.png')->assertNotFound();
            $this->getStore('a', 'media/missing.png')->assertNotFound();
            $this->getStore('a', 'media/pixel.png?store_id='.$this->stores['b']->id)->assertForbidden();
            $this->assertDirectoryDoesNotExist($base.'/tenants/'.$this->stores['b']->id);
        } finally {
            unlink($file);
            foreach ([$directory, dirname($directory), $base.'/tenants', $base] as $path) {
                rmdir($path);
            }
        }
    }
}
