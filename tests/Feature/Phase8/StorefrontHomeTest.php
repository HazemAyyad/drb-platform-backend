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
            $db->exec('CREATE TABLE online_store_home_sections (id INTEGER PRIMARY KEY, key TEXT, section_type TEXT, title_translations TEXT, selection_mode TEXT, selection_config TEXT, is_visible INTEGER, sort_order INTEGER, view_count INTEGER DEFAULT 0)');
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

    public function test_first_run_feeds_are_read_only_and_do_not_override_an_explicitly_hidden_layout(): void
    {
        $db = $this->anchors['a'];
        $db->exec('DELETE FROM online_store_home_section_items');
        $db->exec('DELETE FROM online_store_home_sections');
        $this->getStore('a', 'home')->assertOk()->assertJsonCount(5, 'sections')
            ->assertJsonPath('sections.3.key', 'recent')->assertJsonCount(1, 'sections.3.items');
        $this->assertSame(0, (int) $db->query('SELECT COUNT(*) FROM online_store_home_sections')->fetchColumn());
        $this->exportFeed('fallback', ['home' => json_decode($this->getStore('a', 'home')->assertOk()->getContent())]);
        $db->exec("INSERT INTO online_store_home_sections VALUES(1,'hidden','custom','{}','manual',NULL,0,0,0)");
        $this->getStore('a', 'home')->assertOk()->assertJsonCount(0, 'sections');
        $this->getStore('b', 'home')->assertOk()->assertJsonCount(3, 'sections');
    }

    public function test_promotion_destination_filters_membership_schedule_and_channel_without_repricing_the_feed(): void
    {
        $db = $this->anchors['a'];
        $db->exec("INSERT INTO online_store_promotions(id,name,is_active,applies_to,scope,discount_type,discount_value,priority) VALUES(1,'Selected',1,'retail','targeted','percentage',10,0),(2,'Current winner',1,'retail','global','percentage',20,10)");
        $db->exec("INSERT INTO online_store_promotion_targets VALUES(1,1,'listing',1)");
        $db->exec("UPDATE online_store_banners SET action_type='promotion',action_target_id=1");
        $this->getStore('a', 'home')->assertOk()->assertJsonPath('sections.0.items.0.action_type', 'promotion')->assertJsonPath('sections.0.items.0.action_target_id', 1);
        $this->getStore('a', 'catalog?promotion_id=1')->assertOk()->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.normailPrice', 80);
        $this->exportFeed('promotion', ['home' => json_decode($this->getStore('a', 'home')->assertOk()->getContent()), 'catalog' => json_decode($this->getStore('a', 'catalog?promotion_id=1')->assertOk()->getContent())]);
        $this->getStore('b', 'catalog?promotion_id=1')->assertOk()->assertJsonCount(0, 'rows');
        $db->exec("UPDATE online_store_promotion_targets SET target_type='category',target_id=1");
        $this->getStore('a', 'catalog?promotion_id=1')->assertOk()->assertJsonCount(1, 'rows');
        foreach (["applies_to='wholesale'", "applies_to='retail',starts_at='2099-01-01'", "starts_at=NULL,ends_at='2000-01-01'", 'ends_at=NULL,is_active=0'] as $state) {
            $db->exec('UPDATE online_store_promotions SET '.$state.' WHERE id=1');
            $this->getStore('a', 'catalog?promotion_id=1')->assertOk()->assertJsonCount(0, 'rows');
        }
        $this->getStore('a', 'home')->assertOk()->assertJsonCount(0, 'sections.0.items');
        $this->getStore('a', 'catalog?promotion_id=0')->assertUnprocessable();
    }

    public function test_service_promo_exposes_only_shop_owned_public_translations(): void
    {
        foreach ($this->anchors as $key => $db) {
            $db->exec('ALTER TABLE online_store_settings ADD COLUMN public_information TEXT');
            $db->prepare('UPDATE online_store_settings SET public_information=?')->execute([json_encode(['service' => ['ar' => 'خدمات '.$key, 'en' => 'Services '.$key, 'internal' => 'private'], 'maintenance' => ['ar' => 'Closed'], 'admin_secret' => 'never emit'])]);
            $db->exec("INSERT INTO online_store_home_sections VALUES(5,'maintenance','maintenance','{}','automatic','{\"destination\":\"contact_us\"}',1,4,0)");
        }
        $this->getStore('a', 'home')->assertOk()->assertJsonPath('sections.3.selection_config.body_translations.ar', 'خدمات a')
            ->assertJsonPath('sections.3.selection_config.destination', 'contact')->assertJsonMissingPath('sections.3.selection_config.body_translations.internal');
        $this->getStore('b', 'home')->assertOk()->assertJsonPath('sections.3.selection_config.body_translations.en', 'Services b');
        $this->exportFeed('service', ['home' => json_decode($this->getStore('b', 'home')->assertOk()->getContent())]);
        $this->assertSame(0, (int) $this->anchors['a']->query('SELECT SUM(view_count) FROM online_store_home_sections')->fetchColumn());
    }

    private function exportFeed(string $name, array $body): void
    {
        if (getenv('RETAIL_PHASE8_FEEDS_EXPORT') === '1') {
            $shop = $name === 'service' ? 'b' : 'a';
            foreach (['bootstrap', 'catalog', 'categories'] as $endpoint) {
                if (! isset($body[$endpoint])) {
                    $body[$endpoint] = json_decode($this->getStore($shop, $endpoint)->assertOk()->getContent());
                }
            }
            file_put_contents(base_path('.phase8/home-feed-'.$name.'.json'), json_encode(['synthetic' => true, 'schema' => 1] + $body, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
    }
}
