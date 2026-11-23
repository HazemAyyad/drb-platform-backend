<?php

namespace Tests\Feature\Phase8;

use Tests\Support\Phase8StorefrontTestCase;

class StoreRelatedProductsTest extends Phase8StorefrontTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('platform.storefront_related_enabled', true);
        foreach ($this->anchors as $key => $db) {
            $db->exec('UPDATE online_store_listings SET id=42');
            $db->exec('UPDATE online_store_category_listing SET online_store_listing_id=42');
            $db->exec('UPDATE online_store_media_presentations SET online_store_listing_id=42');
            $db->prepare('INSERT INTO products(id,nameAr,nameEng,nameAbree,descriptionAr,normailPrice,wholesalePrice,stock,product_code) VALUES(2,?,?,?,?,?,13,3,?)')
                ->execute(['Store '.strtoupper($key).' related', 'Related '.$key, 'Related '.$key, 'Synthetic description', $key === 'a' ? 150 : 230, 'TEST2']);
            $db->exec("INSERT INTO online_store_listings(id,product_id,status,readiness_state,sort_order) VALUES(55,2,'published','complete',1),(56,1,'published','complete',2)");
            $db->exec('INSERT INTO online_store_category_listing VALUES(55,1),(55,1),(56,1)');
            foreach ([2 => 55, 3 => 56] as $id => $listing) {
                $db->prepare("INSERT INTO online_store_media_presentations(id,online_store_listing_id,source_type,store_media_path,is_main,is_visible) VALUES(?,?,'store_specific',?,1,1)")
                    ->execute([$id, $listing, 'tenants/'.$this->stores[$key]->id.'/public/related-'.$id.'.jpg']);
            }
        }
    }

    public function test_related_is_a_read_only_retail_lookup_with_distinct_source_and_candidate_identities(): void
    {
        foreach (['a' => 150, 'b' => 230] as $key => $price) {
            $result = $this->getStore($key, 'products/42/related')->assertOk()->assertJsonPath('source_listing_id', 42)
                ->assertJsonPath('source_product_id', 1)->assertJsonPath('category_id', 1)->assertJsonCount(1, 'rows')
                ->assertJsonPath('rows.0.listingId', 55)->assertJsonPath('rows.0.productId', 2)->assertJsonPath('rows.0.normailPrice', $price);
            $this->assertArrayNotHasKey('wholesalePrice', $result->json('rows.0'));
            $this->assertArrayNotHasKey('storePrices', $result->json('rows.0'));
            $this->assertSame(0, (int) $this->anchors[$key]->query('SELECT SUM(view_count) FROM online_store_listings')->fetchColumn());
        }
    }

    public function test_selector_token_fields_and_source_eligibility_are_checked_before_candidates(): void
    {
        $this->getStore('a', 'products/42/related?store_id='.$this->stores['b']->id)->assertForbidden();
        $this->getStore('a', 'products/42/related?category_id=2')->assertUnprocessable();
        $this->withHeader('Authorization', 'Bearer arbitrary')->getStore('a', 'products/42/related')->assertUnauthorized();
        $this->withHeader('Authorization', '');
        $this->getStore('a', 'products/1/related')->assertNotFound();
        $this->anchors['a']->exec("UPDATE online_store_listings SET status='draft' WHERE id=42");
        $this->getStore('a', 'products/42/related')->assertNotFound();
        $this->getStore('b', 'products/42/related')->assertOk();
    }

    public function test_first_active_direct_category_is_deterministic_and_does_not_fall_back_to_other_products(): void
    {
        $db = $this->anchors['a'];
        $db->exec("INSERT INTO online_store_categories(id,parent_id,is_active,sort_order,name_translations) VALUES(2,1,1,-1,'{}')");
        $db->exec('INSERT INTO online_store_category_listing VALUES(42,2)');
        $this->getStore('a', 'products/42/related')->assertOk()->assertJsonPath('category_id', 2)->assertJsonCount(0, 'rows');
        $db->exec('UPDATE online_store_categories SET is_active=0 WHERE id=2');
        $this->getStore('a', 'products/42/related')->assertOk()->assertJsonPath('category_id', 1)->assertJsonCount(1, 'rows');
    }

    public function test_hidden_blocked_and_unscoped_candidate_media_are_excluded(): void
    {
        $db = $this->anchors['a'];
        foreach (['draft', 'published'] as $status) {
            $db->prepare('UPDATE online_store_listings SET status=? WHERE id=55')->execute([$status]);
            $this->getStore('a', 'products/42/related')->assertOk()->assertJsonCount($status === 'draft' ? 0 : 1, 'rows');
        }
        $db->exec('UPDATE products SET is_sale_blocked=1 WHERE id=2');
        $this->getStore('a', 'products/42/related')->assertOk()->assertJsonCount(0, 'rows');
        $db->exec('UPDATE products SET is_sale_blocked=0 WHERE id=2');
        $db->prepare('UPDATE online_store_media_presentations SET store_media_path=? WHERE id=2')->execute(['tenants/'.$this->stores['b']->id.'/public/secret.jpg']);
        $this->getStore('a', 'products/42/related')->assertOk()->assertJsonCount(0, 'rows');
        $this->getStore('b', 'products/42/related')->assertOk()->assertJsonCount(1, 'rows');
    }

    public function test_related_capability_is_independent_of_links_and_obeys_operating_state(): void
    {
        config()->set('platform.storefront_links_enabled', false);
        $this->getStore('a', 'products/42/related')->assertOk();
        $this->anchors['a']->exec('UPDATE online_store_settings SET maintenance_mode=1');
        $this->getStore('a', 'products/42/related')->assertForbidden();
        config()->set('platform.storefront_related_enabled', false);
        $this->getStore('b', 'products/42/related')->assertStatus(503);
        $this->getStore('b', 'bootstrap')->assertOk()->assertJsonPath('capabilities.related_products', false);
    }

    public function test_candidate_count_is_bounded_and_the_order_is_stable(): void
    {
        $db = $this->anchors['a'];
        for ($id = 3; $id <= 18; $id++) {
            $db->exec("INSERT INTO products(id,nameAr,descriptionAr,normailPrice,stock) VALUES($id,'Synthetic related','Synthetic description',100,1)");
            $listing = 100 + $id;
            $db->exec("INSERT INTO online_store_listings(id,product_id,status,readiness_state,sort_order) VALUES($listing,$id,'published','complete',$id)");
            $db->exec("INSERT INTO online_store_category_listing VALUES($listing,1)");
            $db->prepare("INSERT INTO online_store_media_presentations(id,online_store_listing_id,source_type,store_media_path,is_main,is_visible) VALUES(?,?,'store_specific',?,1,1)")
                ->execute([$listing, $listing, 'tenants/'.$this->stores['a']->id.'/public/related-'.$id.'.jpg']);
        }
        $result = $this->getStore('a', 'products/42/related')->assertOk()->assertJsonCount(12, 'rows');
        $this->assertSame([55, ...range(103, 113)], array_column($result->json('rows'), 'listingId'));
    }

    public function test_export_contains_only_real_synthetic_public_contracts(): void
    {
        config()->set('platform.storefront_links_enabled', true);
        $bundle = ['schema' => 1, 'synthetic' => true];
        foreach (['a', 'b'] as $key) {
            foreach (['bootstrap', 'catalog', 'categories', 'products/42', 'products/42/related'] as $endpoint) {
                $name = match ($endpoint) { 'products/42' => 'product', 'products/42/related' => 'related', default => $endpoint };
                $bundle[$key][$name] = json_decode($this->getStore($key, $endpoint)->assertOk()->getContent());
            }
            $this->assertSame(55, $bundle[$key]['related']->rows[0]->listingId);
        }
        if (getenv('RETAIL_PHASE8_RELATED_EXPORT') === '1') {
            file_put_contents(base_path('.phase8/related-contract.json'), json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }
    }
}
