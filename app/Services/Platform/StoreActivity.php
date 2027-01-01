<?php

namespace App\Services\Platform;

use App\Models\Platform\Store;

final class StoreActivity
{
    public const TYPES = ['retail', 'supermarket', 'restaurant', 'general'];

    public static function creatable(): array
    {
        return config('platform.activity_preview_enabled') && config('platform.activity_self_service_enabled')
            ? self::TYPES
            : ['retail'];
    }

    public static function workspace(Store $store): string
    {
        if (config('platform.mode') !== 'platform' || ! config('platform.activity_preview_enabled')) {
            return 'legacy';
        }

        $protected = config('platform.storefront_legacy_link_store_id');
        if ($store->id === $protected
            || in_array($store->id, config('platform.activity_protected_store_ids', []), true)
            || ! in_array($store->id, config('platform.activity_preview_store_ids', []), true)) {
            return 'legacy';
        }

        return in_array($store->business_type, ['supermarket', 'restaurant'], true)
            ? $store->business_type
            : 'legacy';
    }
}
