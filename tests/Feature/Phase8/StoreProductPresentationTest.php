<?php

namespace Tests\Feature\Phase8;

use Tests\Support\Phase8StorefrontTestCase;

class StoreProductPresentationTest extends Phase8StorefrontTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('platform.storefront_links_enabled', true);
        foreach ($this->anchors as $key => $db) {
            $db->exec('UPDATE online_store_listings SET id=42');
            $db->exec('UPDATE online_store_category_listing SET online_store_listing_id=42');
            $db->exec('UPDATE online_store_media_presentations SET online_store_listing_id=42');
            $db->prepare("INSERT INTO online_store_media_presentations(id,online_store_listing_id,source_type,store_media_path,is_main,is_visible) VALUES(2,42,'store_specific',?,0,1)")
                ->execute(['tenants/'.$this->stores[$key]->id.'/public/detail.jpg']);
            $presentation = ['brand_translations' => ['ar' => 'Synthetic '.$key],
                'quick_specs' => [['icon' => 'weight', 'label_translations' => ['ar' => 'وزن مصطنع'], 'value_translations' => ['ar' => '3 kg'], 'private_cost' => 999]],
                'shipping_warranty_translations' => ['ar' => 'سياسة شحن مصطنعة '.$key],
                'return_policy_translations' => ['ar' => 'سياسة إرجاع مصطنعة '.$key], 'private_cost' => 999];
            $db->prepare('UPDATE online_store_listings SET detail_presentation=?')->execute([json_encode($presentation)]);
        }
    }

    public function test_product_presentation_and_gallery_are_public_retail_and_store_bound(): void
    {
        foreach (['a', 'b'] as $key) {
            $response = $this->getStore($key, 'products/42')->assertOk()->assertJsonPath('item.productId', 1)->assertJsonPath('item.listingId', 42)
                ->assertJsonCount(2, 'item.storefrontMedia')->assertJsonPath('item.storePresentation.brand_translations.ar', 'Synthetic '.$key)
                ->assertJsonPath('item.storePresentation.quick_specs.0.value_translations.ar', '3 kg')
                ->assertJsonPath('item.storePresentation.shipping_warranty_translations.ar', 'سياسة شحن مصطنعة '.$key);
            $this->assertArrayNotHasKey('private_cost', $response->json('item.storePresentation'));
            $this->assertArrayNotHasKey('private_cost', $response->json('item.storePresentation.quick_specs.0'));
            $this->assertArrayNotHasKey('wholesalePrice', $response->json('item'));
            $this->assertStringContainsString('/stores/store-'.$key.'/media/detail.jpg', $response->json('item.storefrontMedia.1.path'));
            $this->assertSame(0, (int) $this->anchors[$key]->query('SELECT view_count FROM online_store_listings')->fetchColumn());
        }
    }

    public function test_unscoped_and_other_store_images_never_enter_the_public_gallery(): void
    {
        $db = $this->anchors['a'];
        foreach (['https://dr-bike.shop/detail.jpg', 'tenants/'.$this->stores['b']->id.'/public/private.jpg', 'tenants/'.$this->stores['a']->id.'/public/../private.jpg'] as $path) {
            $db->prepare('UPDATE online_store_media_presentations SET store_media_path=? WHERE id=2')->execute([$path]);
            $this->getStore('a', 'products/42')->assertOk()->assertJsonCount(1, 'item.storefrontMedia');
        }
        $this->getStore('a', 'products/42?store_id='.$this->stores['b']->id)->assertForbidden();
        $this->getStore('b', 'products/42')->assertOk()->assertJsonCount(2, 'item.storefrontMedia');
    }

    public function test_presentation_allows_only_bounded_localized_text_and_known_icons(): void
    {
        $raw = ['brand_translations' => ['ar' => str_repeat('x', 121), 'en' => 'Public brand', 'private_cost' => 'secret'],
            'return_policy_translations' => ['ar' => ['not text']],
            'quick_specs' => array_fill(0, 5, ['icon' => 'https://external.example/icon', 'label_translations' => ['ar' => 'label'], 'value_translations' => ['ar' => 'value']]),
            'private_file' => '/private/secret'];
        $this->anchors['a']->prepare('UPDATE online_store_listings SET detail_presentation=?')->execute([json_encode($raw)]);
        $response = $this->getStore('a', 'products/42')->assertOk()->assertJsonCount(3, 'item.storePresentation.quick_specs')
            ->assertJsonPath('item.storePresentation.quick_specs.0.icon', 'custom');
        $this->assertSame(['en' => 'Public brand'], $response->json('item.storePresentation.brand_translations'));
        $this->assertArrayNotHasKey('private_file', $response->json('item.storePresentation'));
    }

    public function test_export_is_the_actual_synthetic_public_json_including_object_shapes(): void
    {
        $bundle = ['schema' => 1, 'synthetic' => true];
        foreach (['a', 'b'] as $key) {
            foreach (['bootstrap', 'catalog', 'categories', 'products/42'] as $endpoint) {
                $body = json_decode($this->getStore($key, $endpoint)->assertOk()->getContent());
                $bundle[$key][$endpoint === 'products/42' ? 'product' : $endpoint] = $body;
            }
            $this->assertSame(42, $bundle[$key]['product']->item->listingId);
        }
        if (getenv('RETAIL_PHASE8_PRODUCT_EXPORT') === '1') {
            file_put_contents(base_path('.phase8/product-presentation-contract.json'), json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }
    }
}
