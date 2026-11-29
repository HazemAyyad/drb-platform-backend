<?php

namespace App\Support;

use App\Models\AppSetting;
use App\Tenancy\Operations\OperationFailed;
use App\Tenancy\Runtime\IntegrationConnections;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ShiplySettings
{
    public const MODE_TEST = 'test';

    public const MODE_LIVE = 'live';

    /**
     * @return array<string, mixed>
     */
    public static function toArray(): array
    {
        if (config('platform.mode') === 'platform' && ! self::isEnabled()) {
            return ['shiply_enabled' => false, 'shiply_mode' => self::MODE_TEST, 'shiply_is_test' => true,
                'shiply_base_url' => self::baseUrl(self::MODE_TEST), 'shiply_api_configured' => false];
        }
        $mode = self::mode();
        $enabled = config('platform.mode') === 'platform' ? self::isEnabled() : AppSetting::getBool(AppSetting::KEY_SHIPLY_ENABLED, true);

        return [
            'shiply_enabled' => $enabled,
            'shiply_mode' => $mode,
            'shiply_is_test' => $mode === self::MODE_TEST,
            'shiply_base_url' => self::baseUrl($mode),
            'shiply_api_configured' => self::apiKey($mode) !== '',
        ];
    }

    public static function isEnabled(): bool
    {
        if (config('platform.mode') === 'platform') {
            try {
                self::platformConnection();

                return true;
            } catch (OperationFailed) {
                return false;
            }
        }

        return AppSetting::getBool(AppSetting::KEY_SHIPLY_ENABLED, true);
    }

    public static function mode(): string
    {
        if (config('platform.mode') === 'platform') {
            return self::platformConnection()['mode'];
        }
        $mode = strtolower(trim((string) AppSetting::get(AppSetting::KEY_SHIPLY_MODE, self::MODE_TEST)));

        return in_array($mode, [self::MODE_TEST, self::MODE_LIVE], true)
            ? $mode
            : self::MODE_TEST;
    }

    public static function isTestMode(): bool
    {
        return self::mode() === self::MODE_TEST;
    }

    public static function baseUrl(?string $mode = null): string
    {
        $mode = $mode ?? self::mode();
        $region = strtolower((string) config('shiply.region', 'palestine'));

        return (string) (config("shiply.base_urls.{$region}.{$mode}")
            ?? config('shiply.base_urls.palestine.test'));
    }

    public static function apiKey(?string $mode = null): string
    {
        if (config('platform.mode') === 'platform') {
            $settings = self::platformConnection();
            if ($mode !== null && $mode !== $settings['mode']) {
                throw new OperationFailed('shiply_mode_mismatch');
            }

            return $settings['api_key'];
        }
        $mode = $mode ?? self::mode();

        return trim((string) (config("shiply.api_keys.{$mode}") ?? ''));
    }

    public static function webhookUrl(): string
    {
        if (config('platform.mode') === 'platform') {
            // Replacing the old account webhook would affect the original app.
            // The account router must be deployed and proven before registration.
            throw new OperationFailed('shiply_platform_webhook_not_ready');
        }
        $url = rtrim((string) config('app.url'), '/').(string) config('shiply.webhook_path');
        $secret = trim((string) config('shiply.webhook_secret', ''));

        return $secret === ''
            ? $url
            : $url.'?secret='.rawurlencode($secret);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public static function updateFromArray(array $data): array
    {
        if (config('platform.mode') === 'platform') {
            throw new OperationFailed('platform_integration_console_required');
        }
        $validated = Validator::make($data, [
            'shiply_enabled' => ['required', 'boolean'],
            'shiply_mode' => ['required', Rule::in([self::MODE_TEST, self::MODE_LIVE])],
        ])->validate();

        AppSetting::set(AppSetting::KEY_SHIPLY_ENABLED, $validated['shiply_enabled'] ? '1' : '0');
        AppSetting::set(AppSetting::KEY_SHIPLY_MODE, (string) $validated['shiply_mode']);

        return self::toArray();
    }

    private static function platformConnection(): array
    {
        $context = app(TenantContext::class);
        if (! $context->active()) {
            throw new OperationFailed('shiply_store_context_required');
        }

        return app(IntegrationConnections::class)->require($context->store()->id, 'shiply');
    }
}
