<?php

namespace App\Services\Platform;

use App\Http\Middleware\CheckPermission;
use App\Services\BoxAccessService;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Http\Request;

/** Explicit check contracts preserve each original direction-specific permission. */
final class ChecksWorkspace
{
    public const ROUTES = [
        'POST api/add/outgoing/check' => ['Checks Outgoing Create'],
        'POST api/add/outgoing/checks/batch' => ['Checks Outgoing Create'],
        'POST api/cancel/an/outgoing/check' => ['Checks Outgoing View'],
        'POST api/return/an/outgoing/check' => ['Checks Outgoing View'],
        'POST api/cash/an/outgoing/check' => ['Checks Outgoing View'],
        'POST api/cash/an/outgoing/check/to/person' => ['Checks Outgoing View'],
        'GET api/not-cashed/outgoing/checks' => ['Checks Outgoing View'],
        'GET api/partially-paid/outgoing/checks' => ['Checks Outgoing View'],
        'GET api/cashed/to/person/outgoing/checks' => ['Checks Outgoing View'],
        'GET api/cancelled/outgoing/checks' => ['Checks Outgoing View'],
        'GET api/returned/outgoing/checks' => ['Checks Outgoing View'],
        'GET api/general/outgoing/checks/data' => ['Checks Outgoing View'],
        'GET api/general/checks/data/first/page' => ['Checks Incoming View', 'Checks Outgoing View', 'Checks'],
        'GET api/cashed/outgoing/checks' => ['Checks Outgoing View'],
        'GET api/archived/outgoing/checks' => ['Checks Outgoing View'],
        'POST api/edit/outgoing/check' => ['Checks Outgoing View'],
        'POST api/delete/outgoing/check' => ['Checks Outgoing View'],
        'POST api/cash/outgoing/check/from/box' => ['Checks Outgoing View'],
        'POST api/outgoing/checks/partial-settlement' => ['Checks Outgoing View'],
        'POST api/outgoing/checks/update-schedule' => ['Checks Outgoing View'],
        'POST api/add/incoming/check' => ['Checks Incoming Create'],
        'POST api/add/incoming/checks/batch' => ['Checks Incoming Create'],
        'GET api/check-notification-rules' => ['Checks Incoming View', 'Checks Outgoing View'],
        'POST api/check-notification-rules' => ['Checks Incoming View', 'Checks Outgoing View'],
        'GET api/check-notification-rules/check-owner' => ['Checks Incoming View', 'Checks Outgoing View'],
        'PUT api/check-notification-rules/check-owner-phone' => ['Checks Incoming View', 'Checks Outgoing View'],
        'PUT api/check-notification-rules/{rule}' => ['Checks Incoming View', 'Checks Outgoing View'],
        'DELETE api/check-notification-rules/{rule}' => ['Checks Incoming View', 'Checks Outgoing View'],
        'POST api/cash/incoming/check/to/person' => ['Checks Incoming View'],
        'POST api/cash/incoming/check/to/box' => ['Checks Incoming View'],
        'POST api/cancel/an/incoming/check' => ['Checks Incoming View'],
        'POST api/return/an/incoming/check' => ['Checks Incoming View'],
        'POST api/cash/an/incoming/check' => ['Checks Incoming View'],
        'POST api/show/check' => ['Checks Incoming View', 'Checks Outgoing View'],
        'POST api/edit/incoming/check' => ['Checks Incoming View'],
        'POST api/delete/incoming/check' => ['Checks Incoming View'],
        'GET api/not-cashed/incoming/checks' => ['Checks Incoming View'],
        'GET api/cashed/to/person/incoming/checks' => ['Checks Incoming View'],
        'GET api/cancelled/incoming/checks' => ['Checks Incoming View'],
        'GET api/returned/incoming/checks' => ['Checks Incoming View'],
        'GET api/cashed/incoming/checks' => ['Checks Incoming View'],
        'GET api/general/incoming/checks/data' => ['Checks Incoming View'],
        'GET api/cashed/to/box/incoming/checks' => ['Checks Incoming View'],
        'GET api/archived/incoming/checks' => ['Checks Incoming View'],
    ];

    public static function definition(Request $request): ?array
    {
        $route = $request->method().' '.$request->path();
        foreach (self::ROUTES as $pattern => $permissions) {
            $regex = '~^'.str_replace('\{rule\}', '[1-9][0-9]{0,17}', preg_quote($pattern, '~')).'$~D';
            if (preg_match($regex, $route)) {
                return ['permissions' => $permissions, 'write' => ! $request->isMethod('GET') && $pattern !== 'POST api/show/check'];
            }
        }

        return null;
    }

    public static function action(Request $request): ?string
    {
        $definition = self::definition($request);

        return $definition ? ($definition['write'] ? 'checks_write' : 'checks_read') : null;
    }

    public function authorize(Request $request): void
    {
        $definition = self::definition($request);
        if ($request->path() === 'api/show/check' && $definition) {
            $definition['permissions'] = $request->filled('incoming_check_id') ? ['Checks Incoming View'] : ['Checks Outgoing View'];
        }
        if (! $definition || app(CheckPermission::class)->handle($request, fn () => response('', 204), ...$definition['permissions'])->getStatusCode() !== 204) {
            throw new TenantAccessDenied('checks_permission_required');
        }
        if ($definition['write'] && $request->filled('box_id')
            && ! app(BoxAccessService::class)->canAccess($request->user(), (int) $request->input('box_id'))) {
            throw new TenantAccessDenied('box_access_denied');
        }
    }

    public static function upload(Request $request): bool
    {
        return $request->isMethod('POST') && in_array($request->path(), ['api/add/incoming/check', 'api/add/incoming/checks/batch',
            'api/add/outgoing/check', 'api/add/outgoing/checks/batch', 'api/edit/incoming/check', 'api/edit/outgoing/check',
            'api/outgoing/checks/partial-settlement', 'api/outgoing/checks/update-schedule'], true);
    }
}
