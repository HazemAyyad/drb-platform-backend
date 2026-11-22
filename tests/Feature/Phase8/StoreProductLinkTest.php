<?php

namespace Tests\Feature\Phase8;

use App\Tenancy\TenantContext;
use Tests\Support\Phase8StorefrontTestCase;

class StoreProductLinkTest extends Phase8StorefrontTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('platform.storefront_links_enabled', true);
    }

    public function test_product_detail_is_public_retail_read_only_and_store_bound(): void
    {
        foreach (['a' => 100, 'b' => 220] as $shop => $price) {
            $body = $this->getStore($shop, 'products/1')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
                ->assertJsonPath('item.nameAr', 'Store '.strtoupper($shop).' product')->assertJsonPath('item.normailPrice', $price)->json();
            $this->assertArrayNotHasKey('wholesalePrice', $body['item']);
            $this->assertArrayNotHasKey('storePrices', $body['item']);
        }
        $this->assertFalse(app(TenantContext::class)->active());
        $this->getStore('a', 'products/1?price=1')->assertUnprocessable();
        $this->withHeader('Authorization', 'Bearer '.$this->tokens['a'])->getStore('a', 'products/1')->assertUnauthorized();
    }

    public function test_link_identity_is_listing_not_product_and_legacy_mapping_is_explicit(): void
    {
        $this->anchors['a']->exec('UPDATE online_store_listings SET id=42');
        $this->anchors['a']->exec('UPDATE online_store_media_presentations SET online_store_listing_id=42');
        $this->anchors['a']->exec('UPDATE online_store_category_listing SET online_store_listing_id=42');
        $this->getStore('a', 'products/42')->assertOk()->assertJsonPath('item.productId', 1)->assertJsonPath('item.listingId', 42);
        $this->getStore('a', 'products/1')->assertNotFound();
        $this->getStore('a', 'legacy-products/1')->assertNotFound();
        config()->set('platform.storefront_legacy_link_store_id', $this->stores['a']->id);
        $this->getStore('a', 'legacy-products/1')->assertOk()->assertJsonPath('legacy_product_id', 1)->assertJsonPath('item.listingId', 42);
        $this->getStore('b', 'legacy-products/1')->assertNotFound();
        $this->getStore('a', 'bootstrap')->assertJsonPath('capabilities.doctor_bike_legacy_links', true);
        $this->getStore('b', 'bootstrap')->assertJsonPath('capabilities.doctor_bike_legacy_links', false);
    }

    public function test_hidden_blocked_missing_and_disabled_products_fail_closed(): void
    {
        $this->getStore('a', 'products/999')->assertNotFound();
        $this->anchors['a']->exec("UPDATE online_store_listings SET status='draft'");
        $this->getStore('a', 'products/1')->assertNotFound();
        $this->anchors['a']->exec("UPDATE online_store_listings SET status='published'");
        $this->anchors['a']->exec('UPDATE products SET is_sale_blocked=1');
        $this->getStore('a', 'products/1')->assertNotFound();
        config()->set('platform.storefront_links_enabled', false);
        $this->getStore('a', 'products/1')->assertStatus(503);
    }

    public function test_browser_landing_requires_both_slug_and_uuid_and_never_exposes_legacy_routes(): void
    {
        $this->flushHeaders();
        $uri = '/s/store-a/products/1?store_id='.$this->stores['a']->id;
        $response = $this->get($uri)->assertOk()->assertSee('Store A product')->assertSee('100.00')->assertDontSee('wholesalePrice')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertSame([], $response->headers->getCookies());
        $this->get('/s/store-a/products/1')->assertNotFound();
        $this->get('/s/store-a/products/1?store_id='.$this->stores['b']->id)->assertForbidden();
        $this->get($uri.'&user_id=2')->assertUnprocessable();
        $this->get('/store/products/1')->assertStatus(503);
        $this->assertFalse(app(TenantContext::class)->active());
    }

    public function test_landing_escapes_product_content_and_variant_prices_are_real(): void
    {
        $this->anchors['a']->exec("UPDATE products SET nameAr='<script>alert(1)</script>'");
        $this->anchors['a']->exec("INSERT INTO sizes(id,itemId,size) VALUES(1,1,'M')");
        $this->anchors['a']->exec("INSERT INTO size_colors(id,sizeId,colorAr,normailPrice,wholesalePrice,stock) VALUES(1,1,'Black',50,12,3)");
        $this->flushHeaders();
        $this->get('/s/store-a/products/1?store_id='.$this->stores['a']->id)->assertOk()->assertDontSee('<script>', false)
            ->assertSee('&lt;script&gt;', false)->assertSee('50.00')->assertDontSee('100.00');
    }

    public function test_export_two_synthetic_product_link_contracts(): void
    {
        $bundle = ['schema' => 1, 'synthetic' => true];
        foreach (['a', 'b'] as $shop) {
            $this->flushHeaders();
            foreach (['bootstrap', 'catalog', 'categories', 'products/1'] as $path) {
                $bundle[$shop][$path === 'products/1' ? 'product' : $path] = $this->getStore($shop, $path)->assertOk()->json();
            }
        }
        if (getenv('RETAIL_PHASE8_LINKS_EXPORT') === '1') {
            file_put_contents(base_path('.phase8/product-links-contract.json'), json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }
        $this->assertStringNotContainsString('token', json_encode($bundle));
        $this->assertStringNotContainsString('wholesalePrice', json_encode($bundle));
    }
}
