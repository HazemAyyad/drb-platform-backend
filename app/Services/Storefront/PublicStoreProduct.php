<?php

namespace App\Services\Storefront;

use App\Models\Platform\Store;

/** Retail-only DTO shared by public catalog and private customer lists. */
final class PublicStoreProduct
{
    public function mediaPath(?string $path, Store $store): string
    {
        $prefix = 'tenants/'.$store->id.'/public/';

        return is_string($path) && str_starts_with($path, $prefix) && ! str_contains($path, '..')
            && preg_match('~^[a-zA-Z0-9/_.-]+\.(?:jpg|jpeg|png|webp|gif)$~D', $path)
                ? 'api/platform/public/stores/'.$store->slug.'/media/'.substr($path, strlen($prefix)) : '';
    }

    public function row(array $row, Store $store): array
    {
        $public = array_intersect_key($row, array_flip(['id', 'productId', 'listingId', 'listingStatus', 'readinessState',
            'minimum_sale_quantity', 'minimum_purchase_quantity', 'quantity_pricing', 'price_context', 'account_role', 'nameAr', 'nameEng', 'nameAbree', 'isShow', 'descriptionAr', 'descriptionEng', 'descriptionAbree',
            'normailPrice', 'oldPrice', 'stock', 'available', 'purchasable', 'model', 'isNewItem', 'isMoreSales',
            'rate', 'reviewCount', 'manufactureYear', 'discount']));
        $media = [];
        foreach ($row['storefrontMedia'] ?? [] as $image) {
            // No external URLs or legacy/unscoped file paths cross this boundary.
            $path = ltrim((string) ($image['path'] ?? ''), '/');
            $prefix = 'tenants/'.$store->id.'/public/';
            $metadata = is_array($image['media_metadata'] ?? null) ? $image['media_metadata'] : [];
            $video = ($metadata['media_type'] ?? null) === 'video' || str_starts_with((string) ($metadata['mime_type'] ?? ''), 'video/');
            if ($video) {
                $poster = $this->mediaPath($metadata['poster_path'] ?? null, $store);
                if ($poster === '' || isset($metadata['mime_type']) && $metadata['mime_type'] !== 'video/mp4' || ! str_starts_with($path, $prefix) || str_contains($path, '..') || ! preg_match('~^[a-zA-Z0-9/_.-]+\.mp4$~D', $path)) {
                    continue;
                }
                $enabled = (bool) config('platform.storefront_video_enabled');
                $media[] = ['id' => (int) $image['id'], 'path' => $enabled ? 'api/platform/public/stores/'.$store->slug.'/media/'.substr($path, strlen($prefix)) : $poster,
                    'source_type' => $image['source_type'], 'is_main' => (bool) ($image['is_main'] ?? false), 'is_visible' => true, 'sort_order' => count($media),
                    'media_metadata' => $enabled ? ['media_type' => 'video', 'mime_type' => 'video/mp4', 'poster_path' => $poster] : ['media_type' => 'image']];

                continue;
            }
            if (str_starts_with($path, $prefix) && ! str_contains($path, '..')
                && preg_match('~^[a-zA-Z0-9/_.-]+\.(?:jpg|jpeg|png|webp|gif)$~D', $path)) {
                $media[] = ['id' => (int) $image['id'], 'path' => 'api/platform/public/stores/'.$store->slug.'/media/'.substr($path, strlen($prefix)), 'source_type' => $image['source_type'],
                    'is_main' => (bool) ($image['is_main'] ?? false), 'is_visible' => true,
                    'sort_order' => count($media), 'media_metadata' => ['media_type' => 'image']];
            }
        }
        if ($media !== [] && count(array_filter($media, fn ($image) => $image['is_main'])) !== 1) {
            foreach ($media as $index => &$image) {
                $image['is_main'] = $index === 0;
            }
            unset($image);
        }
        // This compatibility shape reuses the app's existing Item/card parsing.
        $sizes = $row['itemSizes'] ?? [];
        foreach ($sizes as &$size) {
            $size = array_intersect_key($size, array_flip(['id', 'itemId', 'size', 'discount', 'description', 'itemSizeColor']));
            $size['itemSizeColor'] = collect($size['itemSizeColor'])->map(fn ($variant) => array_intersect_key($variant,
                array_flip(['id', 'sizeId', 'colorAr', 'colorEn', 'colorAbbr', 'normailPrice', 'discount', 'stock', 'quantity_prices'])))->all();
        }
        unset($size);

        return $public + ['storePresentation' => $this->presentation($row['storePresentation'] ?? null), 'storefrontMedia' => $media, 'normalImagesItems' => array_map(fn ($image) => [
            'id' => $image['id'], 'imageUrl' => $image['media_metadata']['poster_path'] ?? $image['path'], 'itemId' => $public['productId']], $media),
            'viewImagesItems' => [], '_3DImagesItems' => [], 'itemSizes' => $sizes, 'supCategory' => []];
    }

    private function presentation(mixed $raw): object
    {
        $raw = is_array($raw) ? $raw : [];
        $text = static function (mixed $value, int $limit): object {
            return (object) array_filter(array_intersect_key(is_array($value) ? $value : [], array_flip(['ar', 'en', 'he'])),
                fn ($entry) => is_string($entry) && mb_strlen($entry) <= $limit);
        };
        $result = [];
        foreach (['brand_translations' => 120, 'shipping_warranty_translations' => 5000, 'return_policy_translations' => 5000] as $key => $limit) {
            $result[$key] = $text($raw[$key] ?? null, $limit);
        }
        $result['quick_specs'] = collect(is_array($raw['quick_specs'] ?? null) ? $raw['quick_specs'] : [])
            ->filter(fn ($spec) => is_array($spec))->take(3)->map(fn ($spec) => [
                'icon' => in_array($spec['icon'] ?? null, ['speed', 'battery', 'motor', 'range', 'weight', 'warranty', 'stock', 'year', 'model', 'custom'], true) ? $spec['icon'] : 'custom',
                'label_translations' => $text($spec['label_translations'] ?? null, 120),
                'value_translations' => $text($spec['value_translations'] ?? null, 300),
            ])->values()->all();

        return (object) $result;
    }
}
