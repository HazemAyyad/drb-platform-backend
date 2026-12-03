<?php

namespace App\Services\Platform;

use App\Http\Middleware\CheckPermission;
use App\Tenancy\Runtime\IntegrationConnections;
use App\Tenancy\TenantAccessDenied;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;

/** Original device/home ACLs remain authoritative inside the selected shop. */
final class SmartHomeWorkspace
{
    public static function definition(Request $request): ?array
    {
        $route = $request->method().' '.$request->path();
        $id = '[1-9][0-9]{0,17}';
        $read = "~^GET api/smart-home/(?:bootstrap|tuya-user|owners|homes(?:/$id(?:/rooms)?)?|devices(?:/$id(?:/(?:functions|schedules|activity|permissions))?)?|employees/$id/devices|event-logs|scenes(?:/$id)?)$~D";
        if (preg_match($read, $route)) {
            return ['write' => false, 'admin' => (bool) preg_match("~/(?:scenes(?:/$id)?|devices/$id/permissions|employees/$id/devices)$~D", $request->path())];
        }
        $admin = "~^(?:PUT api/smart-home/tuya-user|POST api/smart-home/(?:homes|homes/$id/rooms|devices/(?:sync|register)|scenes(?:/$id/executions)?)|(?:PUT|DELETE) api/smart-home/(?:homes/$id|rooms/$id|scenes/$id)|PUT api/smart-home/(?:devices/reorder|devices/$id/permissions|employees/$id/devices)|PATCH api/smart-home/(?:devices/$id(?:/location)?|devices/$id/functions/$id)|DELETE api/smart-home/devices/$id)$~D";
        if (preg_match($admin, $route)) {
            return ['write' => true, 'admin' => true];
        }
        if (preg_match("~^(?:POST api/smart-home/(?:devices/$id/(?:schedules|status|activity-log|control-log)|event-logs)|(?:PUT|DELETE) api/smart-home/devices/$id/schedules/$id)$~D", $route)) {
            return ['write' => true, 'admin' => false];
        }

        return null;
    }

    public function authorize(Request $request): void
    {
        $definition = self::definition($request);
        if (! $definition || ($definition['admin'] && $request->user()?->type !== 'admin')
            || app(CheckPermission::class)->handle($request, fn () => response('', 204), 'Smart Home')->getStatusCode() !== 204) {
            throw new TenantAccessDenied('smart_home_permission_required');
        }
        self::settings();
    }

    public static function settings(): array
    {
        return app(IntegrationConnections::class)->require(app(TenantContext::class)->store()->id, 'tuya');
    }

    public static function login(int $owner): array
    {
        $settings = self::settings();
        $country = $settings['country_code'] ?? '970';
        if (isset($settings['uid_logins'][(string) $owner])) {
            return ['country_code' => $country] + $settings['uid_logins'][(string) $owner];
        }
        $uid = 'rp_'.str_replace('-', '', app(TenantContext::class)->store()->id).'_'.$owner;

        return ['country_code' => $country, 'uid' => $uid, 'password' => hash_hmac('sha256', $uid, $settings['access_secret'])];
    }
}
