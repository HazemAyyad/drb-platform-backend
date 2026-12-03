<?php

namespace App\Services\Platform;

use App\Tenancy\Operations\OperationFailed;
use App\Tenancy\Operations\TenantFiles;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** Approved Meta CDN files are cached privately; browsers never receive CDN credentials. */
class MetaRemoteMedia
{
    public function reference(string $url): ?string
    {
        if (! self::trusted($url)) return null;
        $hash = hash('sha256', $url);
        Cache::put('meta-remote:'.$hash, $url, now()->addDays(90));

        return 'MetaRemote/'.$hash.'.media';
    }

    public static function trusted(string $url): bool
    {
        $parts = parse_url($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        return strlen($url) <= 16384 && ($parts['scheme'] ?? '') === 'https' && ($parts['port'] ?? 443) === 443
            && ! isset($parts['user']) && ! isset($parts['pass']) && preg_match('/^[a-z0-9.-]+$/D', $host)
            && collect(['fbcdn.net', 'fbsbx.com', 'cdninstagram.com'])->contains(fn ($suffix) => $host === $suffix || str_ends_with($host, '.'.$suffix));
    }

    public function path(string $relative): string
    {
        if (! preg_match('~^MetaRemote/([a-f0-9]{64})\.media$~D', $relative, $match)) throw new OperationFailed('meta_remote_unavailable');
        $files = app(TenantFiles::class);
        $path = $files->path('provider-media/meta-remote/'.$match[1].'.media');
        $manifest = $files->path('provider-media/meta-remote/'.$match[1].'.json');
        if (is_file($path) && is_file($manifest) && ! is_link($path) && ! is_link($manifest)) {
            $meta = json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
            if (filesize($path) === ($meta['bytes'] ?? null) && filesize($path) <= 16777216
                && hash_equals((string) ($meta['sha256'] ?? ''), hash_file('sha256', $path))) return $path;
            throw new OperationFailed('meta_remote_integrity_failed');
        }
        $url = Cache::get('meta-remote:'.$match[1]);
        if (! is_string($url) || ! self::trusted($url) || ! hash_equals($match[1], hash('sha256', $url))) throw new OperationFailed('meta_remote_unavailable');
        $host = parse_url($url, PHP_URL_HOST);
        $addresses = $this->publicAddresses($host);
        if (! is_dir(dirname($path))) mkdir(dirname($path), 0700, true);
        $temporary = $path.'.'.Str::uuid();
        $metaPath = null;
        $stream = null;
        try {
            $response = Http::connectTimeout(3)->timeout(8)->withoutRedirecting()->withOptions([
                'stream' => true, 'curl' => [CURLOPT_RESOLVE => [$host.':443:'.$addresses[0]]],
            ])->get($url);
            if ($response->status() !== 200 || (int) $response->header('Content-Length') > 16777216) throw new OperationFailed('meta_remote_unavailable');
            $stream = $response->toPsrResponse()->getBody();
            $output = fopen($temporary, 'x+b');
            if (! $output) throw new OperationFailed('meta_remote_unavailable');
            $bytes = 0;
            try {
                while (! $stream->eof()) {
                    $chunk = $stream->read(65536);
                    if ($chunk === '' && ! $stream->eof()) throw new OperationFailed('meta_remote_unavailable');
                    $bytes += strlen($chunk);
                    if ($bytes > 16777216 || fwrite($output, $chunk) !== strlen($chunk)) throw new OperationFailed('meta_remote_size_exceeded');
                }
            } finally { fclose($output); }
            if (! $bytes || ! MetaMedia::supportedMime((string) mime_content_type($temporary))) throw new OperationFailed('meta_remote_type_unavailable');
            $meta = ['bytes' => $bytes, 'sha256' => hash_file('sha256', $temporary)];
            if (! rename($temporary, $path)) throw new OperationFailed('meta_remote_unavailable');
            chmod($path, 0600);
            $metaPath = $manifest.'.'.Str::uuid();
            if (file_put_contents($metaPath, json_encode($meta, JSON_THROW_ON_ERROR), LOCK_EX) === false || ! rename($metaPath, $manifest)) throw new OperationFailed('meta_remote_unavailable');
            chmod($manifest, 0600);

            return $path;
        } catch (\Throwable) {
            throw new OperationFailed('meta_remote_unavailable');
        } finally {
            $stream?->close();
            if (is_file($temporary) && ! is_link($temporary)) unlink($temporary);
            if (is_string($metaPath) && is_file($metaPath) && ! is_link($metaPath)) unlink($metaPath);
        }
    }

    protected function publicAddresses(string $host): array
    {
        $addresses = gethostbynamel($host) ?: [];
        if (! $addresses || array_filter($addresses, fn ($address) => ! filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE))) {
            throw new OperationFailed('meta_remote_unavailable');
        }

        return $addresses;
    }
}
