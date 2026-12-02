<?php

namespace App\Services\Platform;

use App\Models\Image3dProduct;
use App\Models\NormalImageProduct;
use App\Models\Product;
use App\Models\ViewImageProduct;
use App\Tenancy\Operations\TenantFiles;
use App\Tenancy\TenantAccessDenied;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/** Product assets live in this tenant's API-served catalog namespace. */
final class ProductMedia
{
    public function image(UploadedFile $file): string
    {
        $types = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];
        $mime = $file->getMimeType();
        $dimensions = $file->isValid() ? @getimagesize($file->getPathname()) : false;
        if (! $dimensions || ($dimensions['mime'] ?? null) !== $mime || ! isset($types[$mime])) {
            throw ValidationException::withMessages(['image' => 'اختر صورة JPEG أو PNG أو WebP أو GIF.']);
        }

        return $this->store($file, 'product-images', $types[$mime], 10485760);
    }

    public function save(Request $request, Product $product): array
    {
        foreach (['normal_images' => NormalImageProduct::class, 'view_images' => ViewImageProduct::class,
            'three_d_images' => Image3dProduct::class] as $field => $model) {
            foreach ($request->file($field, []) ?: [] as $file) {
                $model::create(['itemId' => $product->id, 'imageUrl' => $this->image($file)]);
            }
        }
        if ($request->hasFile('video')) {
            $file = $request->file('video');
            if ($file->getMimeType() !== 'video/mp4') {
                throw ValidationException::withMessages(['video' => 'اختر فيديو بصيغة MP4.']);
            }
            $product->update(['videoUrl' => $this->store($file, 'product-videos', 'mp4', 52428800)]);
        }

        return ['ok' => true];
    }

    private function store(UploadedFile $file, string $bucket, string $extension, int $limit): string
    {
        if (! $file->isValid() || $file->getSize() < 1 || $file->getSize() > $limit) {
            throw ValidationException::withMessages(['file' => 'حجم الملف أكبر من المسموح.']);
        }
        $store = app(TenantContext::class)->store();
        $hash = hash_file('sha256', $file->getPathname());
        $relative = 'public/'.$bucket.'/'.$hash.'.'.$extension;
        $path = app(TenantFiles::class)->path($relative);
        if (is_file($path)) {
            if (! hash_equals($hash, hash_file('sha256', $path))) {
                throw new TenantAccessDenied('product_media_integrity_failed', 503);
            }
        } else {
            if (! is_dir(dirname($path)) && ! mkdir(dirname($path), 0700, true) && ! is_dir(dirname($path))) {
                throw new TenantAccessDenied('product_media_storage_unavailable', 503);
            }
            $stream = @fopen($path, 'x+b');
            if ($stream === false) {
                throw new TenantAccessDenied('product_media_storage_unavailable', 503);
            }
            app(EmployeePrivateMedia::class)->remember($path);
            try {
                if (fwrite($stream, file_get_contents($file->getPathname())) !== $file->getSize()) {
                    throw new TenantAccessDenied('product_media_storage_unavailable', 503);
                }
            } finally {
                fclose($stream);
            }
        }

        return 'tenants/'.$store->id.'/'.$relative;
    }
}
