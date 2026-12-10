<?php

namespace Tests\Feature\Phase9;

use App\Models\Platform\StoreAccessToken;
use App\Services\Platform\EmployeePrivateMedia;
use App\Services\Platform\ImportedMedia;
use App\Tenancy\Operations\TenantFiles;
use App\Tenancy\TenantAccessDenied;
use App\Tenancy\TenantContext;
use Illuminate\Support\Str;
use Tests\Support\Phase8MemoryTestCase;

class ImportedMediaTest extends Phase8MemoryTestCase
{
    public function test_catalog_image_fields_use_owned_private_capabilities_and_reject_foreign_or_tampered_files(): void
    {
        $this->activate('a');
        $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aK1cAAAAASUVORK5CYII=');
        $name = hash('sha256', $bytes).'.png';
        $path = app(TenantFiles::class)->path('public/demo-products/'.$name);
        mkdir(dirname($path), 0700, true);
        file_put_contents($path, $bytes);
        $source = 'tenants/'.$this->stores['a']->id.'/public/demo-products/'.$name;
        $images = app(\App\Services\Platform\PublicProductImages::class);
        $relative = $images->reference($source);
        $this->assertSame($path, $images->path($relative));
        $this->assertNull($images->reference(str_replace($this->stores['a']->id, $this->stores['b']->id, $source)));
        $this->assertNull($images->reference('https://foreign.example/'.$source));
        $response = response()->json(['product_image' => $source, 'product_normalImages' => [$source],
            'product_variantImages' => [$source], 'product_code' => 'unchanged']);
        app(EmployeePrivateMedia::class)->rewrite($response);
        $data = $response->getData(true);
        $this->assertStringContainsString('/api/platform-media/'.$this->stores['a']->id.'/', $data['product_image']);
        $this->assertSame($data['product_image'], $data['product_normalImages'][0]);
        $this->assertSame($data['product_image'], $data['product_variantImages'][0]);
        $this->assertSame('unchanged', $data['product_code']);
        file_put_contents($path, $bytes.'changed');
        try {
            $images->path($relative);
            $this->fail('A changed content-addressed image was accepted.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
            $this->assertSame(404, $error->getStatusCode());
        }
        $this->activate('b');
        try {
            $images->path($relative);
            $this->fail('A foreign store image was accepted.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $error) {
            $this->assertSame(404, $error->getStatusCode());
        }
    }

    public function test_initial_listing_response_signs_resolved_media_paths_without_opening_the_editor(): void
    {
        $this->fixture('a', true);
        $source = 'tenants/'.$this->stores['a']->id.'/public/imported/'.$this->name;
        $response = response()->json(['data' => [[
            'id' => 42,
            'media' => [[
                'source_type' => 'normal_image', 'source_id' => 7,
                'resolved_path' => $source, 'store_media_path' => null,
                'is_main' => true, 'is_visible' => true,
            ]],
        ]], 'meta' => ['current_page' => 1]]);

        app(EmployeePrivateMedia::class)->rewrite($response);

        $data = $response->getData(true);
        $url = $data['data'][0]['media'][0]['resolved_path'];
        $this->assertStringContainsString('/api/platform-media/'.$this->stores['a']->id.'/', $url);
        $this->assertStringContainsString('/ImportedAssets/'.$this->name, $url);
        $request = \Illuminate\Http\Request::create($url);
        $this->assertSame($this->stores['a']->id, app(EmployeePrivateMedia::class)->authenticate($request)->store_id);
        $this->assertSame(7, $data['data'][0]['media'][0]['source_id']);
        $this->assertNull($data['data'][0]['media'][0]['store_media_path']);
        $this->assertSame(1, $data['meta']['current_page']);
    }

    private string $name;

    protected function setUp(): void
    {
        parent::setUp();
        $root = 'F:/retail-platform-build-cache/imported-media-tests/'.Str::uuid();
        config()->set('tenant_operations.files_root', $root.'/files');
        config()->set('tenant_operations.backup_root', $root.'/backups');
        config()->set('app.url', 'https://platform.example');
        $this->name = str_repeat('a', 64).'.png';
    }

    private function activate(string $store): void
    {
        $context = app(TenantContext::class);
        $context->clear();
        $token = StoreAccessToken::findOrFail(explode('.', substr($this->tokens[$store], 4))[0]);
        $context->activate($this->stores[$store], $this->memberships[$store], $token);
    }

    private function fixture(string $store, bool $public = false): string
    {
        $this->activate($store);
        $path = ($public ? 'public/imported/' : 'employee-media/ImportedAssets/').$this->name;
        $files = app(TenantFiles::class);
        $target = $files->path($path);
        mkdir(dirname($target), 0700, true);
        file_put_contents($target, 'Synthetic bytes for '.$store);
        $manifest = ['format' => 1, 'store_id' => $this->stores[$store]->id,
            'files' => [$this->name => ['path' => $path, 'bytes' => filesize($target), 'sha256' => hash_file('sha256', $target)]],
            'references' => ['IncomingCheckImages/front/example.png' => $this->name, 'MaintenanceFiles/example.png' => $this->name,
                'AssetsMedia/images/example.png' => $this->name, 'Papers/example.png' => $this->name,
                'tenants/'.$this->stores[$store]->id.'/public/imported/'.$this->name => $this->name]];
        file_put_contents($files->path('imported-media.json'), json_encode($manifest, JSON_THROW_ON_ERROR));

        return $target;
    }

    protected function tearDown(): void
    {
        app(TenantContext::class)->clear();
        parent::tearDown();
    }

    public function test_imported_references_use_session_capabilities_and_preserve_business_values(): void
    {
        $target = $this->fixture('a');
        $media = new ImportedMedia;
        $relative = $media->reference('https://dr-bike.shop/public/IncomingCheckImages/front/example.png');
        $this->assertSame('ImportedAssets/'.$this->name, $relative);
        $this->assertSame($target, $media->path($relative));
        $response = response()->json(['front_image' => 'public/IncomingCheckImages/front/example.png', 'total' => '199.95']);
        app(EmployeePrivateMedia::class)->rewrite($response);
        $url = $response->getData(true)['front_image'];
        $this->assertStringContainsString('/api/platform-media/'.$this->stores['a']->id.'/', $url);
        $this->assertStringContainsString('/ImportedAssets/'.$this->name, $url);
        $this->assertStringNotContainsString('IncomingCheckImages', $url);
        $this->assertSame('199.95', $response->getData(true)['total']);
    }

    public function test_editing_keeps_selected_imported_evidence_under_its_original_stored_name(): void
    {
        $target = $this->fixture('a');
        $url = app(EmployeePrivateMedia::class)->url('ImportedAssets/'.$this->name);
        $request = \Illuminate\Http\Request::create('/synthetic', 'POST', ['files' => [$url]]);
        $kept = \App\Http\Controllers\API\CommonUse::handleImageUpdate($request, 'files', 'MaintenanceFiles', ['example.png', 'removed.png']);
        $this->assertSame(['example.png'], $kept);
        $this->assertFileExists($target);
        $assets = \App\Http\Controllers\API\Assets::handleMediaUpdate(
            \Illuminate\Http\Request::create('/synthetic', 'POST', ['media' => [$url]]), 'media', 'AssetsMedia', ['example.png']);
        $this->assertSame(['example.png'], $assets);
        $this->assertSame('example.png', app(ImportedMedia::class)->retainedName($url, ['Papers'], ['example.png']));
        $this->assertNull(app(ImportedMedia::class)->retainedName($url, ['Papers'], ['unrelated.png']));
    }

    public function test_public_catalog_and_staff_resolve_the_same_owned_file_without_source_fallback(): void
    {
        $target = $this->fixture('a', true);
        $media = new ImportedMedia;
        $relative = $media->reference('tenants/'.$this->stores['a']->id.'/public/imported/'.$this->name);
        $this->assertSame($target, $media->path($relative));
        $this->assertNull($media->reference('https://other.example/IncomingCheckImages/front/example.png'));
        $this->assertNull($media->reference('public/IncomingCheckImages/../front/example.png'));
        $this->assertNull($media->reference('public/IncomingCheckImages/front/missing.png'));
        $this->expectException(TenantAccessDenied::class);
        $media->path('ImportedAssets/'.str_repeat('b', 64).'.png');
    }

    public function test_reused_reader_clears_its_mapping_between_shops_with_colliding_imported_names(): void
    {
        $targetA = $this->fixture('a');
        $reader = new ImportedMedia;
        $this->assertSame($targetA, $reader->path('ImportedAssets/'.$this->name));
        $targetB = $this->fixture('b');
        $this->assertSame($targetB, $reader->path('ImportedAssets/'.$this->name));
        $this->assertSame('Synthetic bytes for b', file_get_contents($reader->path('ImportedAssets/'.$this->name)));
        $this->assertNull($reader->reference('tenants/'.$this->stores['a']->id.'/public/imported/'.$this->name));
        $this->assertNotSame($targetA, $targetB);
    }

    public function test_changed_store_or_unsafe_manifest_path_cannot_escape_its_namespace(): void
    {
        $this->fixture('a');
        $path = app(TenantFiles::class)->path('imported-media.json');
        $manifest = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $manifest['files'][$this->name]['path'] = '../../another-store/secret.png';
        file_put_contents($path, json_encode($manifest));
        $this->expectException(TenantAccessDenied::class);
        (new ImportedMedia)->path('ImportedAssets/'.$this->name);
    }
}
