<?php

namespace App\Services\Platform;

use App\Tenancy\Operations\TenantFiles;
use App\Tenancy\TenantContext;

/** Staff reads of owned content-addressed catalog images, never legacy URLs. */
final class PublicProductImages
{
    public function reference(string $value): ?string
    {
        $url = parse_url($value);
        if ($url === false || isset($url['host']) && strtolower($url['host']) !== strtolower((string) parse_url(config('app.url'), PHP_URL_HOST))) {
            return null;
        }
        $prefix = 'tenants/'.app(TenantContext::class)->store()->id.'/public/';
        $path = ltrim($url['path'] ?? '', '/');
        if (preg_match('~^'.preg_quote($prefix, '~').'product-videos/([a-f0-9]{64}\.mp4)$~D', $path, $video)) {
            return 'PublicProductVideos/'.$video[1];
        }
        if (! preg_match('~^'.preg_quote($prefix, '~').'(imported|demo-products|product-images)/([a-f0-9]{64}\.(?:jpg|jpeg|png|webp|gif))$~D', $path, $parts)) {
            return null;
        }

        return 'PublicProductImages/'.$parts[1].'_'.$parts[2];
    }

    public function path(string $relative): string
    {
        if (preg_match('~^PublicProductVideos/([a-f0-9]{64})\.mp4$~D', $relative, $video)) {
            $path = app(TenantFiles::class)->path('public/product-videos/'.$video[1].'.mp4');
            abort_unless(is_file($path) && ! is_link($path) && filesize($path) <= 52428800
                && mime_content_type($path) === 'video/mp4' && hash_equals($video[1], hash_file('sha256', $path)), 404);

            return $path;
        }
        abort_unless(preg_match('~^PublicProductImages/(imported|demo-products|product-images)_([a-f0-9]{64})\.(jpg|jpeg|png|webp|gif)$~D', $relative, $parts), 404);
        $path = app(TenantFiles::class)->path('public/'.$parts[1].'/'.$parts[2].'.'.$parts[3]);
        abort_unless(is_file($path) && ! is_link($path) && filesize($path) <= 10485760
            && in_array(mime_content_type($path), ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)
            && hash_equals($parts[2], hash_file('sha256', $path)), 404);

        return $path;
    }
}
