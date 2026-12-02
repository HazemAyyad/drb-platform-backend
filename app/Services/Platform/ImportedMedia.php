<?php

namespace App\Services\Platform;

use App\Tenancy\Operations\TenantFiles;
use App\Tenancy\TenantAccessDenied;
use App\Tenancy\TenantContext;

/** References imported from a snapshot resolve exclusively inside this store. */
final class ImportedMedia
{
    private ?array $manifest = null;

    private ?string $storeId = null;

    private bool $loaded = false;

    /** A selected capability can preserve only files already on this record. */
    public function retainedName(string $value, array $folders, array $currentFiles): ?string
    {
        $path = parse_url($value, PHP_URL_PATH);
        $name = basename(is_string($path) ? rawurldecode($path) : '');
        foreach ($currentFiles as $current) {
            if (! is_string($current)) {
                continue;
            }
            if (basename($current) === $name) {
                return $current;
            }
            if (str_contains($value, '/ImportedAssets/')) {
                foreach ($folders as $folder) {
                    if ($this->reference($folder.'/'.$current) === 'ImportedAssets/'.$name
                        || $this->reference($current) === 'ImportedAssets/'.$name) {
                        return $current;
                    }
                }
            }
        }

        return null;
    }

    public function reference(string $value, string $field = ''): ?string
    {
        $manifest = $this->manifest();
        if ($manifest === null) {
            return null;
        }
        $url = parse_url($value);
        if ($url === false || isset($url['scheme']) && ! in_array(strtolower($url['scheme']), ['http', 'https'], true)) {
            return null;
        }
        $hosts = ['dr-bike.shop', 'www.dr-bike.shop', strtolower((string) parse_url(config('app.url'), PHP_URL_HOST))];
        if (isset($url['host']) && ! in_array(strtolower($url['host']), $hosts, true)) {
            return null;
        }
        $path = ltrim(rawurldecode($url['path'] ?? ''), '/');
        if (str_starts_with($path, 'public/')) {
            $path = substr($path, 7);
        }
        if (str_contains($path, '\\') || str_contains($path, "\0") || array_intersect(explode('/', $path), ['', '.', '..'])
            || str_starts_with($path, 'tenants/') && ! str_starts_with($path, 'tenants/'.$this->storeId.'/public/imported/')) {
            return null;
        }
        if (! str_contains($path, '/') && $field === 'profile_image_path') {
            $path = 'EmployeeImages/'.$path;
        }
        $name = $manifest['references'][$path] ?? null;

        return is_string($name) && isset($manifest['files'][$name]) ? 'ImportedAssets/'.$name : null;
    }

    public function path(string $relative): string
    {
        if (! preg_match('~^ImportedAssets/([a-f0-9]{64}\.[a-z0-9]{1,6})$~D', $relative, $match)) {
            throw new TenantAccessDenied('private_media_unavailable', 404);
        }
        $manifest = $this->manifest();
        $file = $manifest['files'][$match[1]] ?? null;
        if (! is_array($file)) {
            throw new TenantAccessDenied('private_media_unavailable', 404);
        }
        $path = app(TenantFiles::class)->path($file['path']);
        if (! is_file($path) || is_link($path) || filesize($path) !== $file['bytes']) {
            throw new TenantAccessDenied('private_media_unavailable', 404);
        }
        if (str_ends_with($relative, '.svg') && (($file['safe_svg'] ?? false) !== true
            || ! hash_equals($file['sha256'], hash_file('sha256', $path))
            || ! SafeImportedSvg::valid(file_get_contents($path)))) {
            throw new TenantAccessDenied('private_media_unavailable', 404);
        }

        return $path;
    }

    private function manifest(): ?array
    {
        $context = app(TenantContext::class);
        if (! $context->active()) {
            throw new TenantAccessDenied('private_media_unavailable', 404);
        }
        $id = $context->store()->id;
        if ($this->storeId === $id && $this->loaded) {
            return $this->manifest;
        }
        $this->manifest = null;
        $this->storeId = $id;
        $this->loaded = false;
        $path = app(TenantFiles::class)->path('imported-media.json');
        if (! is_file($path)) {
            $this->loaded = true;

            return null;
        }
        if (is_link($path) || filesize($path) > 4 * 1024 * 1024) {
            throw new TenantAccessDenied('private_media_unavailable', 404);
        }
        try {
            $manifest = json_decode(file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw new TenantAccessDenied('private_media_unavailable', 404);
        }
        if (($manifest['format'] ?? null) !== 1 || ($manifest['store_id'] ?? '') !== $id
            || ! is_array($manifest['files'] ?? null) || ! is_array($manifest['references'] ?? null)
            || count($manifest['files']) > 100000) {
            throw new TenantAccessDenied('private_media_unavailable', 404);
        }
        foreach ($manifest['files'] as $name => $file) {
            if (! is_string($name) || ! preg_match('/^[a-f0-9]{64}\.[a-z0-9]{1,6}$/D', $name)
                || ! is_array($file) || ! is_int($file['bytes'] ?? null) || $file['bytes'] < 1
                || ! in_array($file['path'] ?? '', ['employee-media/ImportedAssets/'.$name, 'public/imported/'.$name], true)
                || ! is_string($file['sha256'] ?? null) || ! preg_match('/^[a-f0-9]{64}$/D', $file['sha256'])) {
                throw new TenantAccessDenied('private_media_unavailable', 404);
            }
        }
        $this->manifest = $manifest;
        $this->loaded = true;

        return $manifest;
    }
}
