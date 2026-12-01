<?php

namespace Tests\Feature\Phase9;

use Illuminate\Support\Str;
use Tests\Support\Phase8StorefrontTestCase;

class ImportedSvgMediaTest extends Phase8StorefrontTestCase
{
    private string $name;

    private string $svg;

    private string $target;

    protected function setUp(): void
    {
        parent::setUp();
        $root = 'F:/retail-platform-build-cache/imported-svg-tests/'.Str::uuid();
        config()->set('tenant_operations.files_root', $root.'/files');
        config()->set('tenant_operations.backup_root', $root.'/backups');
        $this->name = str_repeat('a', 64).'.svg';
        $this->svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 20 20"><circle cx="10" cy="10" r="8" fill="#00796b"/></svg>';
        $namespace = $root.'/files/tenants/'.$this->stores['a']->id;
        mkdir($namespace.'/public/imported', 0700, true);
        $this->target = $namespace.'/public/imported/'.$this->name;
        file_put_contents($this->target, $this->svg);
        $manifest = ['format' => 1, 'store_id' => $this->stores['a']->id, 'references' => [],
            'files' => [$this->name => ['path' => 'public/imported/'.$this->name, 'bytes' => strlen($this->svg),
                'sha256' => hash('sha256', $this->svg), 'safe_svg' => true]]];
        file_put_contents($namespace.'/imported-media.json', json_encode($manifest));
    }

    public function test_only_approved_static_svg_is_served_for_its_own_shop_with_a_sandbox_policy(): void
    {
        $response = $this->getStore('a', 'media/imported/'.$this->name)->assertOk()
            ->assertHeader('Content-Type', 'image/svg+xml')->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Security-Policy', "sandbox; default-src 'none'; style-src 'unsafe-inline'");
        $this->assertSame($this->svg, file_get_contents($response->baseResponse->getFile()->getPathname()));
        $this->assertStringStartsWith('attachment;', $response->headers->get('Content-Disposition'));
        $this->getStore('b', 'media/imported/'.$this->name)->assertNotFound();
        $this->getStore('a', 'media/unregistered.svg')->assertNotFound();
    }

    public function test_an_imported_svg_changed_after_approval_is_not_served_even_if_its_size_is_unchanged(): void
    {
        file_put_contents($this->target, str_replace('#00796b', '#ff0000', $this->svg));
        clearstatcache(true, $this->target);
        $this->getStore('a', 'media/imported/'.$this->name)->assertNotFound();
    }
}
