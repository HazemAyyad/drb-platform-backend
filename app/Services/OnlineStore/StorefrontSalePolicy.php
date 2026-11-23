<?php

namespace App\Services\OnlineStore;

use App\Models\OnlineStore\OnlineStoreListing;
use App\Models\OnlineStore\OnlineStoreSettings;
use Illuminate\Validation\ValidationException;

/** Merchant configuration, independent from account/financial party identity. */
final class StorefrontSalePolicy
{
    private ?string $mode = null;

    public function clear(): void
    {
        $this->mode = null;
    }

    public function load(bool $lock = false): void
    {
        $settings = OnlineStoreSettings::query()->when($lock, fn ($query) => $query->lockForUpdate())->find(OnlineStoreSettings::SINGLETON_ID);
        $this->mode = $settings?->sales_mode ?? 'both';
    }

    public function channels(OnlineStoreListing $listing): array
    {
        if ($this->mode === null) {
            $this->load();
        }
        $mode = $this->mode;
        $released = config('platform.mode') !== 'platform' || config('platform.storefront_wholesale_enabled');

        return [
            'retail' => in_array($mode, ['retail', 'both'], true) && ($listing->retail_enabled ?? true),
            'wholesale' => $released && in_array($mode, ['wholesale', 'both'], true) && ($listing->wholesale_enabled ?? true),
        ];
    }

    public function eligible(OnlineStoreListing $listing, bool $approved): bool
    {
        return $approved || ($listing->wholesale_min_quantity !== null && $listing->wholesale_eligibility === 'everyone');
    }

    public function priceContext(OnlineStoreListing $listing, string $role, bool $approved, int $productQuantity): string
    {
        $channels = $this->channels($listing);
        $threshold = $listing->wholesale_min_quantity;
        if ($channels['wholesale'] && $threshold !== null && $this->eligible($listing, $approved) && $productQuantity >= $threshold) {
            return 'wholesale';
        }
        if ($channels['wholesale'] && $threshold === null && $approved && ($role === 'seller' || ! $channels['retail'])) {
            return 'wholesale';
        }
        if ($channels['retail']) {
            return 'retail';
        }
        throw ValidationException::withMessages(['items' => ['This product is not available for the selected sale channel and quantity.']]);
    }

    public function catalogContext(OnlineStoreListing $listing, string $role, bool $approved): ?string
    {
        $channels = $this->channels($listing);
        if ($channels['wholesale'] && $approved && $role === 'seller' && $listing->wholesale_min_quantity === null) {
            return 'wholesale';
        }
        if ($channels['retail']) {
            return 'retail';
        }
        if ($channels['wholesale'] && $this->eligible($listing, $approved)) {
            return 'wholesale';
        }

        return null;
    }

    public function catalogSql(string $role, bool $approved): array
    {
        if ($this->mode === null) {
            $this->load();
        }
        $released = config('platform.mode') !== 'platform' || config('platform.storefront_wholesale_enabled');
        $retail = in_array($this->mode, ['retail', 'both'], true) ? 'COALESCE(online_store_listings.retail_enabled,1)=1' : '0=1';
        $wholesale = $released && in_array($this->mode, ['wholesale', 'both'], true) ? 'COALESCE(online_store_listings.wholesale_enabled,1)=1' : '0=1';
        $eligible = $approved ? '1=1' : "(online_store_listings.wholesale_min_quantity IS NOT NULL AND online_store_listings.wholesale_eligibility='everyone')";
        $prefer = $approved && $role === 'seller' ? "({$wholesale} AND online_store_listings.wholesale_min_quantity IS NULL)" : '0=1';

        return ['visible' => "({$retail}) OR (({$wholesale}) AND ({$eligible}))",
            'minimum' => "GREATEST(COALESCE(online_store_listings.minimum_sale_quantity,1),CASE WHEN ({$retail}) THEN 1 ELSE COALESCE(online_store_listings.wholesale_min_quantity,1) END)",
            'context' => "CASE WHEN ({$prefer}) THEN 'wholesale' WHEN ({$retail}) THEN 'retail' ELSE 'wholesale' END"];
    }
}
