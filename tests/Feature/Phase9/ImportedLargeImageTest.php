<?php

namespace Tests\Feature\Phase9;

use Illuminate\Support\Str;
use Tests\Support\Phase8StorefrontTestCase;

class ImportedLargeImageTest extends Phase8StorefrontTestCase
{
    public function test_original_large_images_require_own_registry_and_keep_a_bounded_size(): void
    {
        $root = 'F:/retail-platform-build-cache/imported-large-image-tests/'.Str::uuid();
        config()->set('tenant_operations.files_root', $root);
        $namespace = $root.'/tenants/'.$this->stores['a']->id;
        mkdir($namespace.'/public/imported', 0700, true);
        $name = str_repeat('a', 64).'.png';
        $path = $namespace.'/public/imported/'.$name;
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a8xkAAAAASUVORK5CYII=');
        $handle = fopen($path, 'wb');
        fwrite($handle, $png);
        ftruncate($handle, 5242881);
        fclose($handle);
        $manifest = ['format' => 1, 'store_id' => $this->stores['a']->id, 'references' => [],
            'files' => [$name => ['path' => 'public/imported/'.$name, 'bytes' => 5242881,
                'sha256' => hash_file('sha256', $path)]]];
        file_put_contents($namespace.'/imported-media.json', json_encode($manifest));
        $this->getStore('a', 'media/imported/'.$name)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->getStore('b', 'media/imported/'.$name)->assertNotFound();
        copy($path, $namespace.'/public/unregistered.png');
        copy($path, $namespace.'/public/imported/'.str_repeat('b', 64).'.png');
        $this->getStore('a', 'media/unregistered.png')->assertNotFound();
        $this->getStore('a', 'media/imported/'.str_repeat('b', 64).'.png')->assertNotFound();
        $handle = fopen($path, 'ab');
        ftruncate($handle, 10485761);
        fclose($handle);
        clearstatcache(true, $path);
        $manifest['files'][$name]['bytes'] = 10485761;
        $manifest['files'][$name]['sha256'] = hash_file('sha256', $path);
        file_put_contents($namespace.'/imported-media.json', json_encode($manifest));
        $this->getStore('a', 'media/imported/'.$name)->assertNotFound();
    }
}
