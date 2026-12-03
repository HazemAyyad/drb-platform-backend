<?php

namespace App\Services\Platform;

use App\Models\Platform\Store;
use App\Tenancy\Operations\OperationFailed;
use App\Tenancy\Operations\TenantFiles;
use App\Tenancy\Runtime\OwnedMetaTransport;
use App\Tenancy\StoreResolver;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Immutable owned attachments; Meta fetches short-lived capabilities, never staff tokens. */
final class MetaMedia
{
    private const EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp',
        'video/mp4' => 'mp4', 'video/quicktime' => 'mov', 'video/webm' => 'webm', 'audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a',
        'audio/x-m4a' => 'm4a', 'audio/ogg' => 'ogg', 'audio/wav' => 'wav', 'audio/x-wav' => 'wav', 'application/pdf' => 'pdf',
        'application/msword' => 'doc', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx'];

    public function upload(UploadedFile $file): string
    {
        return $this->publish($file->getRealPath());
    }

    public static function supportedMime(string $mime): bool
    {
        return isset(self::EXTENSIONS[$mime]);
    }

    public function fromReference(string $url): string
    {
        $relative = app(ImportedMedia::class)->reference($url) ?? app(PublicProductImages::class)->reference($url) ?? $this->reference($url)
            ?? app(MetaRemoteMedia::class)->reference($url);
        if (! $relative) throw new OperationFailed('meta_owned_media_required');

        return $this->publish(app(EmployeePrivateMedia::class)->path($relative));
    }

    public function publish(string $source): string
    {
        OwnedMetaTransport::settings();
        $mime = is_file($source) && ! is_link($source) ? mime_content_type($source) : false;
        if (! isset(self::EXTENSIONS[$mime ?: '']) || filesize($source) > 16777216) {
            throw new OperationFailed('meta_media_not_supported');
        }
        $name = hash_file('sha256', $source).'.'.self::EXTENSIONS[$mime];
        $target = app(TenantFiles::class)->path('provider-media/meta/'.$name);
        if (! is_dir(dirname($target))) mkdir(dirname($target), 0700, true);
        if (! is_file($target)) {
            $temporary = $target.'.'.Str::uuid();
            if (! copy($source, $temporary) || ! hash_equals(explode('.', $name)[0], hash_file('sha256', $temporary)) || ! rename($temporary, $target)) {
                if (is_file($temporary) && ! is_link($temporary)) unlink($temporary);
                throw new OperationFailed('meta_media_copy_failed');
            }
            chmod($target, 0600);
        }
        $this->path('SocialMessages/'.$name);
        $operation = (string) request()->header('X-Operation-ID');
        if (! Str::isUuid($operation)) throw new OperationFailed('meta_operation_required');
        $expires = Cache::remember('meta-media:'.$operation.':'.$name, now()->addDay(), fn () => now()->addDay()->timestamp);
        $store = app(TenantContext::class)->store();

        return rtrim(config('app.url'), '/').'/s/'.$store->slug.'/meta-media/'.$name.'/'.$expires.'/'.$this->signature($store, $name, $expires);
    }

    public function path(string $relative, ?Store $store = null): string
    {
        if (! preg_match('~^SocialMessages/([a-f0-9]{64})\.([a-z0-9]{2,5})$~D', $relative, $match)
            || ! in_array($match[2], self::EXTENSIONS, true)) throw new OperationFailed('meta_media_unavailable');
        $files = app(TenantFiles::class);
        $store ??= app(TenantContext::class)->store();
        $path = $files->within($files->namespace($store->id), 'provider-media/meta/'.$match[1].'.'.$match[2]);
        if (! is_file($path) || is_link($path) || filesize($path) > 16777216 || ! hash_equals($match[1], hash_file('sha256', $path))
            || (self::EXTENSIONS[mime_content_type($path)] ?? null) !== $match[2]) throw new OperationFailed('meta_media_unavailable');

        return $path;
    }

    public function reference(string $url): ?string
    {
        $store = app(TenantContext::class)->store();
        $parts = parse_url($url);
        if (! is_array($parts) || isset($parts['host']) && strtolower($parts['host']) !== strtolower((string) parse_url(config('app.url'), PHP_URL_HOST))) return null;
        if (preg_match('~^/s/'.preg_quote($store->slug, '~').'/meta-media/([a-f0-9]{64}\.[a-z0-9]{2,5})/[0-9]{10,11}/[a-f0-9]{64}$~D', $parts['path'] ?? '', $match)) {
            return 'SocialMessages/'.$match[1];
        }

        return null;
    }

    private function signature(Store $store, string $name, int $expires): string
    {
        $connection = DB::connection('platform')->table('platform_integration_connections')->where(['store_id' => $store->id,
            'environment' => config('platform_runtime.environment'), 'provider' => 'meta', 'enabled' => true])->first();
        if (! $connection || ! is_string(config('app.key')) || config('app.key') === '') throw new OperationFailed('meta_media_unavailable');

        return hash_hmac('sha256', $store->id.'|'.$connection->id.'|'.$connection->version.'|'.$name.'|'.$expires, (string) config('app.key'));
    }

    public function show(Request $request, string $slug, string $name, int $expires, string $signature)
    {
        abort_if($request->bearerToken() || $request->allFiles() !== [], 404);
        $store = Store::where('slug', $slug)->firstOrFail();
        abort_if($request->hasHeader('X-Store-ID') && $request->header('X-Store-ID') !== $store->id, 404);
        app(StoreResolver::class)->requireStore($store);
        try {
            abort_unless($expires >= now()->timestamp && $expires <= now()->addDays(2)->timestamp
                && hash_equals($this->signature($store, $name, $expires), $signature), 404);
            $path = $this->path('SocialMessages/'.$name, $store);
        }
        catch (OperationFailed) { abort(404); }

        return response()->file($path, ['Content-Type' => mime_content_type($path), 'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff', 'X-Robots-Tag' => 'noindex', 'Referrer-Policy' => 'no-referrer',
            'Content-Security-Policy' => "default-src 'none'; sandbox"]);
    }
}
