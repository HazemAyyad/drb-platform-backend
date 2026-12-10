<?php

namespace App\Services\Platform;

use App\Models\Platform\Store;
use App\Models\Platform\StoreBranding;
use App\Tenancy\Operations\StoreOperationLock;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class Branding
{
    public const PRIMARY = '#6B65BD';

    public const SECONDARY = '#0F0F31';

    public function payload(Store $store, ?StoreBranding $row = null): array
    {
        $row ??= StoreBranding::where('store_id', $store->id)->first();

        return $this->formatPayload($store, $row);
    }

    public function pickerPayload(Store $store, ?StoreBranding $row): ?array
    {
        $payload = $this->formatPayload($store, $row);
        if ($payload['logo_base64'] !== null) {
            return $payload;
        }
        if (! preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/D', $store->slug)) {
            return null;
        }
        $path = resource_path('branding/store-picker/'.$store->slug.'.png');
        if (! is_file($path) || ($logo = file_get_contents($path)) === false) {
            return null;
        }

        return array_replace($payload, ['customized' => true, 'logo_base64' => base64_encode($logo)]);
    }

    private function formatPayload(Store $store, ?StoreBranding $row): array
    {
        $customized = (bool) ($row?->customized ?? false);

        return ['schema_version' => 1, 'store_id' => $store->id, 'store_slug' => $store->slug,
            'version' => (int) ($row?->version ?? 1), 'customized' => $customized,
            'display_name' => $row?->display_name ?? $store->name,
            'primary_color' => $customized ? $row->primary_color : self::PRIMARY,
            'secondary_color' => $customized ? $row->secondary_color : self::SECONDARY,
            'invoice_label' => $row?->invoice_label,
            'logo_base64' => $customized ? $row?->logo_base64 : null,
            'splash_policy' => 'preserve_original'];
    }

    public function update(PlatformApiContext $context, string $storeId, array $data): array
    {
        return app(StoreOperationLock::class)->run($storeId, function () use ($context, $storeId, $data): array {
            $member = app(StoreIdentity::class)->member($context->user, $storeId, true);

            return DB::connection('platform')->transaction(function () use ($context, $member, $data): array {
                $row = StoreBranding::firstOrCreate(['store_id' => $member->store_id], [
                    'display_name' => $member->store->name, 'primary_color' => self::PRIMARY,
                    'secondary_color' => self::SECONDARY]);
                $row = StoreBranding::whereKey($row->id)->lockForUpdate()->firstOrFail();
                if ((int) $row->version !== (int) $data['expected_version']) {
                    throw new TenantAccessDenied('branding_version_conflict', 409);
                }
                foreach (['primary_color' => 3.0, 'secondary_color' => 4.5] as $key => $minimum) {
                    if (self::contrastOnWhite($data[$key]) < $minimum) {
                        throw ValidationException::withMessages([$key => 'اختر لونًا أوضح على الخلفية البيضاء.']);
                    }
                }
                $before = $this->payload($member->store, $row);
                $row->fill(['display_name' => $data['display_name'],
                    'primary_color' => strtoupper($data['primary_color']),
                    'secondary_color' => strtoupper($data['secondary_color']),
                    'customized' => $data['customized'], 'invoice_label' => $data['invoice_label'] ?? null]);
                if ($data['remove_logo'] ?? false) {
                    $row->logo_base64 = null;
                } elseif (! empty($data['logo_base64'])) {
                    $row->logo_base64 = $this->raster($data['logo_base64']);
                }
                if ($row->isDirty()) {
                    $row->version = (int) $row->version + 1;
                    $row->save();
                    $after = $this->payload($member->store, $row);
                    // Audit metadata, never a large image body.
                    unset($before['logo_base64'], $after['logo_base64']);
                    app(PlatformAudit::class)->record('branding.updated', $row, $before, $after, $context->user->id);
                }

                return $this->payload($member->store, $row);
            });
        });
    }

    public static function contrastOnWhite(string $hex): float
    {
        $rgb = sscanf($hex, '#%02x%02x%02x');
        $linear = array_map(function ($channel): float {
            $value = $channel / 255;

            return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, $rgb);

        return 1.05 / (0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2] + 0.05);
    }

    public function raster(string $base64, string $field = 'logo_base64'): string
    {
        $bytes = base64_decode($base64, true);
        $size = $bytes === false ? false : @getimagesizefromstring($bytes);
        if (! $size || strlen($bytes) > 196608 || $size[0] > 1024 || $size[1] > 1024
            || ! in_array($size['mime'], ['image/png', 'image/jpeg', 'image/webp'], true)) {
            throw ValidationException::withMessages([$field => 'اختر صورة PNG أو JPEG أو WebP لا تتجاوز 192 كيلوبايت.']);
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw ValidationException::withMessages([$field => 'تعذر قراءة الصورة.']);
        }
        ob_start();
        imagesavealpha($image, true);
        imagepng($image);
        $png = ob_get_clean();
        imagedestroy($image);
        if (strlen($png) > 196608) {
            throw ValidationException::withMessages([$field => 'صغّر الصورة قبل الحفظ.']);
        }

        return base64_encode($png);
    }
}
