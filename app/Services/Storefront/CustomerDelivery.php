<?php

namespace App\Services\Storefront;

use App\Models\AppSetting;
use App\Models\City;
use App\Models\Store\StoreShiplyCity;
use App\Models\Store\StoreShiplyVillage;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Validation\ValidationException;

/** Reads tenant-local, synchronized destinations. No carrier request or global cache. */
final class CustomerDelivery
{
    public function mode(): string
    {
        $mode = AppSetting::query()->where('key', AppSetting::KEY_SHIPLY_MODE)->value('value');
        if ($mode !== null && ! in_array($mode, ['test', 'live'], true)) {
            throw new TenantAccessDenied('customer_shipping_unavailable', 503);
        }

        return $mode ?? 'test';
    }

    private function carrierCity(City $city): ?StoreShiplyCity
    {
        if (! config('platform.storefront_shipping_enabled') || ! ctype_digit((string) $city->shiply_area_code)) {
            return null;
        }
        $enabled = AppSetting::query()->where('key', AppSetting::KEY_SHIPLY_ENABLED)->value('value');
        if ($enabled !== null && ! in_array(strtolower(trim((string) $enabled)), ['1', 'true', 'yes', 'on'], true)) {
            return null;
        }
        $rows = StoreShiplyCity::where('mode', $this->mode())->where('shiply_id', (int) $city->shiply_area_code)->whereNull('deleted_at_remote')->limit(2)->get();

        return $rows->count() === 1 ? $rows->first() : null;
    }

    public function cities(): array
    {
        return City::where('is_active', true)->orderBy('sort_order')->orderBy('id')->limit(200)->get()->map(function (City $city) {
            $fee = $city->currentDeliveryFee();
            if ($fee === null || ! is_finite($fee) || $fee < 0) {
                return null;
            }
            $carrier = $this->carrierCity($city);
            // A stale/ambiguous carrier mapping cannot silently become local delivery.
            if (config('platform.storefront_shipping_enabled') && $city->shiply_area_code && ! $carrier) {
                return null;
            }

            return ['id' => (int) $city->id, 'name' => (string) ($city->name_ar ?: $city->name_en), 'delivery_fee' => (float) $fee,
                'shiply_city_id' => $carrier ? (int) $carrier->shiply_id : null, 'requires_village' => $carrier !== null];
        })->filter()->values()->all();
    }

    public function villages(int $cityId): array
    {
        if (! config('platform.storefront_shipping_enabled')) {
            throw new TenantAccessDenied('customer_shipping_unavailable', 503);
        }
        $city = City::where('is_active', true)->findOrFail($cityId);
        $carrier = $this->carrierCity($city);
        abort_unless($carrier, 404);
        $rows = StoreShiplyVillage::where('mode', $this->mode())->where('shiply_city_id', $carrier->shiply_id)
            ->whereNull('deleted_at_remote')->where('is_closed', false)->orderBy('name')->orderBy('shiply_id')->limit(501)->get();
        if ($rows->count() > 500) {
            throw new TenantAccessDenied('customer_shipping_unavailable', 503);
        }

        return ['city_id' => $cityId, 'shiply_city_id' => (int) $carrier->shiply_id, 'villages' => $rows->map(fn ($row) => ['id' => (int) $row->shiply_id, 'name' => (string) $row->name])->all()];
    }

    public function destination(int $cityId, ?int $shiplyCityId, ?int $villageId): array
    {
        $city = City::where('is_active', true)->find($cityId);
        if (! $city) {
            throw ValidationException::withMessages(['city_id' => ['Select an active delivery city.']]);
        }
        if ($shiplyCityId !== null || $villageId !== null) {
            $carrier = $this->carrierCity($city);
            $village = $carrier && $shiplyCityId === (int) $carrier->shiply_id && $villageId !== null
                ? StoreShiplyVillage::where('mode', $this->mode())->where('shiply_city_id', $carrier->shiply_id)->where('shiply_id', $villageId)->whereNull('deleted_at_remote')->where('is_closed', false)->first() : null;
            if (! $village) {
                throw ValidationException::withMessages(['shiply_village_id' => ['Select an available village belonging to this city.']]);
            }

            return ['city_id' => $cityId, 'shiply_city_id' => $shiplyCityId, 'shiply_village_id' => $villageId, 'shiply_city_name' => (string) $carrier->name, 'shiply_village_name' => (string) $village->name, 'shiply_mode' => $this->mode()];
        }
        if (config('platform.storefront_shipping_enabled') && $city->shiply_area_code) {
            throw ValidationException::withMessages(['shiply_village_id' => ['A current delivery village is required for this city.']]);
        }

        return ['city_id' => $cityId, 'shiply_city_id' => null, 'shiply_village_id' => null, 'shiply_city_name' => null, 'shiply_village_name' => null, 'shiply_mode' => null];
    }
}
