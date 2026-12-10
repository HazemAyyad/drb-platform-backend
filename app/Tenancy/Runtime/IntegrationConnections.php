<?php

namespace App\Tenancy\Runtime;

use App\Models\Platform\Store;
use App\Services\Platform\PlatformAudit;
use App\Tenancy\Operations\OperationFailed;
use App\Tenancy\StoreResolver;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class IntegrationConnections
{
    public const PROVIDERS = ['fcm', 'smtp', 'pusher', 'shiply', 'whatsapp', 'meta', 'fingerprint', 'tuya', 'sms'];

    public function save(string $storeId, string $provider, array $settings, bool $enabled = false): string
    {
        if (! app()->runningInConsole() || config('platform.mode') !== 'platform'
            || ! in_array($provider, self::PROVIDERS, true) || ! Str::isUuid($storeId)) {
            throw new OperationFailed('invalid_integration_binding');
        }
        app(StoreResolver::class)->requireStore(Store::findOrFail($storeId));
        if (strlen(json_encode($settings, JSON_THROW_ON_ERROR)) > 131072) {
            throw new OperationFailed('integration_settings_too_large');
        }
        $this->validate($provider, $settings);

        return DB::connection('platform')->transaction(function () use ($storeId, $provider, $settings, $enabled) {
            $db = DB::connection('platform')->table('platform_integration_connections');
            $key = ['store_id' => $storeId, 'environment' => config('platform_runtime.environment'), 'provider' => $provider];
            $before = (clone $db)->where($key)->lockForUpdate()->first();
            $id = $before?->id ?? (string) Str::uuid();
            $db->updateOrInsert($key, ['id' => $id, 'enabled' => $enabled, 'version' => ($before?->version ?? 0) + 1,
                'encrypted_settings' => Crypt::encryptString(json_encode($settings, JSON_THROW_ON_ERROR)),
                'created_at' => $before?->created_at ?? now(), 'updated_at' => now()]);
            app(PlatformAudit::class)->record('runtime.integration_configured', Store::findOrFail($storeId),
                $before ? ['provider' => $provider, 'enabled' => (bool) $before->enabled, 'version' => $before->version] : null,
                ['provider' => $provider, 'enabled' => $enabled, 'version' => ($before?->version ?? 0) + 1,
                    'environment' => config('platform_runtime.environment')]);

            return $id;
        });
    }

    public function require(string $storeId, string $provider): array
    {
        $row = DB::connection('platform')->table('platform_integration_connections')->where([
            'store_id' => $storeId, 'environment' => config('platform_runtime.environment'), 'provider' => $provider, 'enabled' => true,
        ])->first();
        if (! $row) {
            throw new OperationFailed('integration_not_configured');
        }
        $settings = json_decode(Crypt::decryptString($row->encrypted_settings), true, flags: JSON_THROW_ON_ERROR);
        $this->validate($provider, $settings);
        if ($provider === 'fingerprint') {
            $others = DB::connection('platform')->table('platform_integration_connections')->where('provider', 'fingerprint')->where('environment', config('platform_runtime.environment'))->where('enabled', true)->where('store_id', '!=', $storeId)->get();
            foreach ($others as $other) {
                $candidate = json_decode(Crypt::decryptString($other->encrypted_settings), true, flags: JSON_THROW_ON_ERROR);
                if (($candidate['device_serial'] ?? null) === $settings['device_serial']) {
                    throw new OperationFailed('fingerprint_device_already_claimed');
                }
            }
        }

        return $settings;
    }

    public function validate(string $provider, array $settings): void
    {
        $keys = match ($provider) {
            'fcm' => ['project_id', 'service_account'],
            'smtp' => ['host', 'port', 'username', 'password', 'from_address', 'from_name'],
            'pusher' => ['app_id', 'key', 'secret', 'cluster'],
            'shiply' => ['api_key', 'webhook_secret', 'mode'],
            'whatsapp' => ['phone_number_id', 'access_token', 'app_secret', 'verify_token'],
            'meta' => ['page_id', 'page_access_token', 'app_secret', 'verify_token'],
            'fingerprint' => ['device_serial', 'webhook_secret'],
            'tuya' => ['access_id', 'access_secret', 'region'],
            'sms' => ['account_sid', 'auth_token', 'from'],
            default => throw new OperationFailed('invalid_integration_provider'),
        };
        $optional = match ($provider) {
            'fingerprint' => ['adms_source_ip'],
            'tuya' => ['uid_logins', 'country_code'],
            'meta' => ['instagram_business_account_id', 'api_version', 'receive_mode', 'app_mode', 'app_published'],
            default => [],
        };
        if (array_diff(array_keys($settings), [...$keys, ...$optional]) || array_diff($keys, array_keys($settings))) {
            throw new OperationFailed('invalid_integration_settings');
        }
        foreach ($settings as $key => $value) {
            if ($key === 'adms_source_ip' && ! filter_var($value, FILTER_VALIDATE_IP)) {
                throw new OperationFailed('invalid_adms_source_ip');
            }
            if ($provider === 'meta' && $key === 'app_published') {
                if (! is_bool($value)) throw new OperationFailed('invalid_meta_account_settings');
                continue;
            } elseif ($provider === 'meta' && $key === 'app_secret' && $value === '' && ($settings['receive_mode'] ?? null) === 'poll') {
                // Polling authenticates with the page token; an unsigned webhook stays closed.
                continue;
            } elseif ($provider === 'tuya' && $key === 'uid_logins') {
                if (! is_array($value) || count($value) > 1000) {
                    throw new OperationFailed('invalid_tuya_uid_bindings');
                }
                foreach ($value as $owner => $login) {
                    if (! preg_match('/^[1-9][0-9]{0,17}$/D', (string) $owner) || ! is_array($login)
                        || array_keys($login) !== ['uid', 'password'] || ! is_string($login['uid'])
                        || ! preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $login['uid'])
                        || ! is_string($login['password']) || ! preg_match('/^[a-f0-9]{64}$/D', $login['password'])) {
                        throw new OperationFailed('invalid_tuya_uid_bindings');
                    }
                }
            } elseif ($provider === 'tuya' && $key === 'country_code' && (! is_string($value) || ! preg_match('/^[0-9]{1,6}$/D', $value))) {
                throw new OperationFailed('invalid_tuya_country_code');
            } elseif ($key === 'service_account') {
                if (! is_array($value) || ($value['type'] ?? null) !== 'service_account'
                    || ($value['project_id'] ?? null) !== $settings['project_id']
                    || ! is_string($value['private_key'] ?? null) || ! str_contains($value['private_key'], 'PRIVATE KEY')
                    || ! filter_var($value['client_email'] ?? '', FILTER_VALIDATE_EMAIL)) {
                    throw new OperationFailed('invalid_firebase_service_account');
                }
            } elseif ($key === 'port') {
                if ($value !== 465 && $value !== 587) {
                    throw new OperationFailed('smtp_tls_required');
                }
            } elseif (! is_string($value) || trim($value) === '' || strlen($value) > 8192 || str_contains($value, "\0")) {
                throw new OperationFailed('invalid_integration_settings');
            }
        }
        if ($provider === 'smtp' && (! filter_var($settings['from_address'], FILTER_VALIDATE_EMAIL)
            || ! preg_match('/^[a-z0-9][a-z0-9.-]+$/Di', $settings['host']) || ! str_contains($settings['host'], '.'))) {
            throw new OperationFailed('invalid_smtp_settings');
        }
        if ($provider === 'pusher' && (! preg_match('/^[a-z0-9-]{2,20}$/D', $settings['cluster'])
            || ! ctype_digit($settings['app_id']))) {
            throw new OperationFailed('invalid_pusher_settings');
        }
        if ($provider === 'shiply' && ! in_array($settings['mode'], ['test', 'live'], true)) {
            throw new OperationFailed('invalid_shiply_mode');
        }
        if ($provider === 'meta' && (! preg_match('/^[0-9]{1,64}$/D', $settings['page_id'])
            || isset($settings['instagram_business_account_id']) && ! preg_match('/^[0-9]{1,64}$/D', $settings['instagram_business_account_id'])
            || isset($settings['api_version']) && ! preg_match('/^v[0-9]{1,3}\.[0-9]{1,2}$/D', $settings['api_version'])
            || isset($settings['receive_mode']) && ! in_array($settings['receive_mode'], ['webhook', 'poll'], true)
            || isset($settings['app_mode']) && ! in_array($settings['app_mode'], ['development', 'live'], true))) {
            throw new OperationFailed('invalid_meta_account_settings');
        }
    }
}
