<?php

namespace Tests\Feature\Phase8;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\Phase8StorefrontTestCase;

class StoreVideoTest extends Phase8StorefrontTestCase
{
    private string $videoRoot;

    private string $content;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('platform.storefront_video_enabled', true);
        $this->videoRoot = base_path('.phase8/video-fixture-'.Str::uuid());
        config()->set('tenant_operations.files_root', $this->videoRoot);
        // ISO BMFF transport bytes only; this does not claim a decodable movie.
        $this->content = hex2bin('000000186674797069736f6d0000020069736f6d69736f32').pack('N', 16).'mdat'.str_repeat("\0", 8);
        foreach ($this->stores as $shop => $store) {
            $directory = $this->videoRoot.'/tenants/'.$store->id.'/public';
            mkdir($directory, 0700, true);
            file_put_contents($directory.'/demo.mp4', $this->content);
            file_put_contents($directory.'/poster.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aD1sAAAAASUVORK5CYII='));
            $metadata = ['media_type' => 'video', 'mime_type' => 'video/mp4', 'poster_path' => 'tenants/'.$store->id.'/public/poster.png', 'private_cost' => 999];
            $this->anchors[$shop]->prepare("INSERT INTO online_store_media_presentations(id,online_store_listing_id,source_type,store_media_path,is_main,is_visible,sort_order,media_metadata) VALUES(2,1,'store_specific',?,0,1,1,?)")->execute(['tenants/'.$store->id.'/public/demo.mp4', json_encode($metadata)]);
        }
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->videoRoot) && is_dir($this->videoRoot)) {
                $base = realpath(base_path('.phase8'));
                $target = realpath($this->videoRoot);
                if (! $base || ! $target || ! str_starts_with(strtolower(str_replace('\\', '/', $target)), strtolower(str_replace('\\', '/', $base)).'/video-fixture-') || is_link($target)) {
                    throw new \LogicException('Unsafe video fixture cleanup.');
                }
                File::deleteDirectory($target);
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_video_contract_is_public_bounded_to_the_store_and_uses_a_scoped_image_poster(): void
    {
        foreach (['a', 'b'] as $shop) {
            $response = $this->getStore($shop, 'catalog')->assertOk()->assertJsonCount(2, 'rows.0.storefrontMedia')->assertJsonPath('rows.0.storefrontMedia.1.media_metadata.media_type', 'video')->assertJsonPath('rows.0.storefrontMedia.1.media_metadata.mime_type', 'video/mp4');
            $this->assertSame('api/platform/public/stores/store-'.$shop.'/media/poster.png', $response->json('rows.0.storefrontMedia.1.media_metadata.poster_path'));
            $this->assertSame('api/platform/public/stores/store-'.$shop.'/media/poster.png', $response->json('rows.0.normalImagesItems.1.imageUrl'));
            $this->assertArrayNotHasKey('private_cost', $response->json('rows.0.storefrontMedia.1.media_metadata'));
        }
        config()->set('platform.storefront_video_enabled', false);
        $this->getStore('a', 'catalog')->assertOk()->assertJsonPath('rows.0.storefrontMedia.1.media_metadata.media_type', 'image');
        $this->getStore('a', 'media/demo.mp4')->assertNotFound();
        $this->getStore('a', 'bootstrap')->assertOk()->assertJsonPath('capabilities.product_video', false);
    }

    public function test_native_get_range_and_seek_are_served_with_the_actual_mime_and_no_redirects(): void
    {
        $this->getStore('a', 'media/demo.mp4?store_id='.$this->stores['a']->id)->assertOk()->assertHeader('Content-Type', 'video/mp4')->assertHeader('Accept-Ranges', 'bytes')->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeaderMissing('Location');
        $this->head('/api/platform/public/stores/store-a/media/demo.mp4', ['X-Store-ID' => $this->stores['a']->id])->assertOk()->assertHeader('Content-Length', (string) strlen($this->content));
        $this->withHeader('Range', 'bytes=8-15');
        $partial = $this->getStore('a', 'media/demo.mp4')->assertStatus(206)->assertHeader('Content-Range', 'bytes 8-15/'.strlen($this->content))->assertHeader('Content-Length', '8');
        ob_start();
        $partial->baseResponse->sendContent();
        $bytes = ob_get_clean();
        $this->assertSame(substr($this->content, 8, 8), $bytes);
        $this->withHeader('Range', 'bytes=999999-1000000');
        $this->getStore('a', 'media/demo.mp4')->assertStatus(416);
        $this->flushHeaders();
        $this->getStore('a', 'media/demo.mp4?store_id='.$this->stores['b']->id)->assertForbidden();
    }

    public function test_video_and_poster_paths_reject_external_other_store_private_and_traversal_sources(): void
    {
        $prefix = 'tenants/'.$this->stores['a']->id.'/public/';
        foreach (['https://foreign.example/demo.mp4', 'tenants/'.$this->stores['b']->id.'/public/demo.mp4', $prefix.'../private/demo.mp4', $prefix.'demo.mov'] as $path) {
            $this->anchors['a']->prepare('UPDATE online_store_media_presentations SET store_media_path=? WHERE id=2')->execute([$path]);
            $this->getStore('a', 'catalog')->assertOk()->assertJsonCount(1, 'rows.0.storefrontMedia');
        }
        $this->anchors['a']->prepare('UPDATE online_store_media_presentations SET store_media_path=? WHERE id=2')->execute([$prefix.'demo.mp4']);
        foreach (['https://foreign.example/poster.png', 'tenants/'.$this->stores['b']->id.'/public/poster.png', $prefix.'../private.png', $prefix.'demo.mp4'] as $poster) {
            $this->anchors['a']->prepare('UPDATE online_store_media_presentations SET media_metadata=? WHERE id=2')->execute([json_encode(['media_type' => 'video', 'poster_path' => $poster])]);
            $this->getStore('a', 'catalog')->assertOk()->assertJsonCount(1, 'rows.0.storefrontMedia');
        }
        $this->getStore('a', 'media/../demo.mp4')->assertNotFound();
        $this->getStore('a', 'media/demo.mov')->assertNotFound();
    }

    public function test_video_rejects_disguised_or_oversized_files_and_never_creates_an_unknown_public_namespace(): void
    {
        $path = $this->videoRoot.'/tenants/'.$this->stores['a']->id.'/public/demo.mp4';
        file_put_contents($path, '<html>not video</html>');
        $this->getStore('a', 'media/demo.mp4')->assertNotFound();
        file_put_contents($path, $this->content);
        $file = fopen($path, 'r+b');
        ftruncate($file, 52428801);
        fclose($file);
        clearstatcache(true, $path);
        $this->getStore('a', 'media/demo.mp4')->assertNotFound();
        $this->getStore('b', 'media/missing.mp4')->assertNotFound();
        $this->getStore('b', 'media/nested/missing.mp4')->assertNotFound();
        $this->assertDirectoryDoesNotExist($this->videoRoot.'/tenants/'.$this->stores['b']->id.'/public/nested');
    }

    public function test_video_main_and_disabled_video_fallback_keep_one_main_asset_and_export_actual_contracts(): void
    {
        $bundle = ['schema' => 1, 'synthetic' => true];
        foreach (['a', 'b'] as $shop) {
            $this->anchors[$shop]->exec('UPDATE online_store_media_presentations SET is_main=(id=2)');
            $bundle[$shop]['bootstrap'] = $this->getStore($shop, 'bootstrap')->assertOk()->json();
            $bundle[$shop]['catalog'] = $this->getStore($shop, 'catalog')->assertOk()->json();
            $this->assertSame(1, count(array_filter($bundle[$shop]['catalog']['rows'][0]['storefrontMedia'], fn ($media) => $media['is_main'])));
            $this->assertSame('video', $bundle[$shop]['catalog']['rows'][0]['storefrontMedia'][1]['media_metadata']['media_type']);
        }
        config()->set('platform.storefront_video_enabled', false);
        $this->getStore('a','catalog')->assertOk()->assertJsonPath('rows.0.storefrontMedia.1.is_main',true)->assertJsonPath('rows.0.storefrontMedia.1.media_metadata.media_type','image');
        if (getenv('RETAIL_PHASE8_VIDEO_EXPORT') === '1') {
            file_put_contents(base_path('.phase8/video-contract.json'),json_encode($bundle,JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
        }
    }
}
