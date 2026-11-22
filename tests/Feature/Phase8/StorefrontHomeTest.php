<?php

namespace Tests\Feature\Phase8;

use Illuminate\Support\Facades\DB;
use Tests\Support\Phase8StorefrontTestCase;

class StorefrontHomeTest extends Phase8StorefrontTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('platform.storefront_home_enabled', true);
        foreach ($this->anchors as $key => $db) {
            $db->exec("CREATE TABLE online_store_home_sections (id INTEGER PRIMARY KEY, key TEXT, section_type TEXT, title_translations TEXT, selection_mode TEXT, selection_config TEXT, is_visible INTEGER, sort_order INTEGER, view_count INTEGER DEFAULT 0)");
            $db->exec('CREATE TABLE online_store_home_section_items (id INTEGER PRIMARY KEY, home_section_id INTEGER, target_type TEXT, target_id INTEGER, sort_order INTEGER)');
            $db->exec('CREATE TABLE online_store_banners (id INTEGER PRIMARY KEY, image_path TEXT, title_translations TEXT, content_translations TEXT, is_active INTEGER, starts_at TEXT, ends_at TEXT, sort_order INTEGER, action_type TEXT, action_target_id INTEGER, action_url TEXT, click_count INTEGER DEFAULT 0)');
            $db->exec("INSERT INTO online_store_home_sections VALUES (1,'hero','hero','{}','dedicated_banners',NULL,1,0,0), (2,'categories','categories','{}','manual',NULL,1,1,0), (3,'featured','custom','{}','manual',NULL,1,2,0), (4,'hidden','custom','{}','manual',NULL,0,3,0)");
            $db->exec("INSERT INTO online_store_home_section_items VALUES (1,2,'category',1,0),(2,3,'listing',1,0)");
            $path = 'tenants/'.$this->stores[$key]->id.'/public/hero.jpg';
            $db->prepare("INSERT INTO online_store_banners VALUES (1,?,?,'{}',1,NULL,NULL,0,'listing',1,NULL,0)")->execute([$path, json_encode(['ar' => 'Hero '.$key])]);
        }
    }

    public function test_home_reuses_composition_but_only_emits_store_scoped_public_retail_content(): void
    {
        foreach (['a', 'b'] as $key) {
            $response = $this->getStore($key, 'home')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
                ->assertJsonPath('store.id', $this->stores[$key]->id)->assertJsonCount(3, 'sections')
                ->assertJsonPath('sections.0.items.0.title_translations.ar', 'Hero '.$key)
                ->assertJsonPath('sections.0.items.0.target_listing.listingId', 1)
                ->assertJsonPath('sections.2.items.0.listing.nameAr', 'Store '.strtoupper($key).' product');
            $this->assertArrayNotHasKey('wholesalePrice', $response->json('sections.2.items.0.listing'));
            $this->assertArrayNotHasKey('storePrices', $response->json('sections.0.items.0.target_listing'));
            $this->assertStringContainsString('stores/store-'.$key.'/media/', $response->json('sections.0.items.0.image_path'));
            $this->assertSame(0, (int) $this->anchors[$key]->query('SELECT SUM(view_count) FROM online_store_home_sections')->fetchColumn());
            $this->assertSame(0, (int) $this->anchors[$key]->query('SELECT SUM(click_count) FROM online_store_banners')->fetchColumn());
        }
        $this->assertSame(['platform'], array_keys(DB::getConnections()));
    }

    public function test_home_blocks_identity_bearer_flags_and_unsupported_fields(): void
    {
        $this->getStore('a', 'home?store_id='.$this->stores['b']->id)->assertForbidden();
        $this->getStore('a', 'home?include_cost=1')->assertUnprocessable();
        $this->withHeader('Authorization', 'Bearer arbitrary')->getStore('a', 'home')->assertUnauthorized();
        $this->withHeader('Authorization', '');
        config()->set('platform.storefront_home_enabled', false);
        $this->getStore('a', 'home')->assertStatus(503);
        $this->getStore('a', 'bootstrap')->assertOk()->assertJsonPath('capabilities.home', false);
    }

    public function test_hidden_targets_and_other_store_media_are_not_exposed(): void
    {
        $db = $this->anchors['a'];
        $db->prepare('UPDATE online_store_banners SET image_path=?')->execute(['tenants/'.$this->stores['b']->id.'/public/secret.jpg']);
        $db->exec("UPDATE online_store_categories SET image_path='https://dr-bike.shop/legacy.png'");
        $this->getStore('a', 'home')->assertOk()->assertJsonPath('sections.0.items.0.image_path', '')
            ->assertJsonPath('sections.1.items.0.category.imageUrl', '');
        $db->exec("UPDATE online_store_listings SET status='draft'");
        $this->getStore('a', 'home')->assertOk()->assertJsonCount(0, 'sections.0.items')->assertJsonCount(0, 'sections.2.items');
        $this->getStore('b', 'home')->assertOk()->assertJsonCount(1, 'sections.2.items');
    }

    public function test_automatic_sections_use_original_eligibility_and_no_popup_or_analytics_queries(): void
    {
        $db = $this->anchors['a'];
        $db->exec("UPDATE online_store_home_sections SET selection_mode='automatic', selection_config='{\"selector\":\"home\",\"limit\":1}' WHERE id=3");
        $this->getStore('a', 'home')->assertOk()->assertJsonCount(1, 'sections.2.items');
        $db->exec('UPDATE products SET is_sale_blocked=1');
        $this->getStore('a', 'home')->assertOk()->assertJsonCount(0, 'sections.2.items');
        // No popup tables exist in this synthetic schema: composition must stay independent.
        $this->assertSame(0, (int) $db->query('SELECT SUM(view_count) FROM online_store_home_sections')->fetchColumn());
    }

    public function test_export_contains_only_the_two_synthetic_public_home_contracts(): void
    {
        $bundle = ['synthetic' => true, 'schema' => 1];
        foreach (['a', 'b'] as $key) {
            foreach (['bootstrap', 'home', 'catalog', 'categories'] as $endpoint) {
                $bundle[$key][$endpoint] = json_decode($this->getStore($key, $endpoint)->assertOk()->getContent());
            }
            $this->assertInstanceOf(\stdClass::class, $bundle[$key]['home']->sections[0]->title_translations);
        }
        if (getenv('RETAIL_PHASE8_HOME_EXPORT') === '1') {
            file_put_contents(base_path('.phase8/home-contract.json'), json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }
        $this->assertSame('Store A product', $bundle['a']['home']->sections[2]->items[0]->listing->nameAr);
    }

    public function test_banner_urls_are_https_without_credentials_and_internal_actions_remain_local(): void
    {
        $db = $this->anchors['a'];
        $db->exec("UPDATE online_store_banners SET action_type='url', action_target_id=NULL, action_url='https://shop.example/info'");
        $this->getStore('a', 'home')->assertOk()->assertJsonPath('sections.0.items.0.action_type', 'url')
            ->assertJsonPath('sections.0.items.0.action_url', 'https://shop.example/info');
        foreach (['http://shop.example/', 'https://user:pass@shop.example/'] as $url) {
            $db->prepare('UPDATE online_store_banners SET action_url=?')->execute([$url]);
            $this->getStore('a', 'home')->assertOk()->assertJsonPath('sections.0.items.0.action_type', 'none')
                ->assertJsonPath('sections.0.items.0.action_url', null);
        }
        $db->exec("UPDATE online_store_banners SET action_type='category',action_target_id=1,action_url=NULL");
        $this->getStore('a', 'home')->assertOk()->assertJsonPath('sections.0.items.0.action_type', 'category');
        $db->exec('UPDATE online_store_categories SET is_active=0');
        $this->getStore('a', 'home')->assertOk()->assertJsonCount(0, 'sections.0.items')->assertJsonCount(0, 'sections.1.items');
    }

    public function test_home_obeys_store_operating_state_and_banner_schedule(): void
    {
        $this->anchors['a']->exec("UPDATE online_store_banners SET starts_at='2099-01-01 00:00:00'");
        $this->getStore('a', 'home')->assertOk()->assertJsonCount(0, 'sections.0.items');
        $this->anchors['a']->exec('UPDATE online_store_settings SET maintenance_mode=1');
        $this->getStore('a', 'home')->assertForbidden();
        $this->getStore('b', 'home')->assertOk()->assertJsonCount(1, 'sections.0.items');
    }
}
