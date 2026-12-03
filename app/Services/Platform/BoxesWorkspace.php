<?php

namespace App\Services\Platform;

use App\Http\Middleware\CheckPermission;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Http\Request;

/** Cash movements retain the original box visibility and permission rules. */
final class BoxesWorkspace
{
    public const READS = ['GET api/get/shown/boxes', 'GET api/get/hidden/boxes', 'GET api/all/box/logs',
        'POST api/show/box', 'POST api/box/logs/data', 'POST api/box/logs/report'];

    public const WRITES = ['POST api/add/box', 'POST api/edit/box', 'POST api/add/box/balance',
        'POST api/transfer/box/balance', 'POST api/delete/box'];

    public static function action(Request $request): ?string
    {
        $route = $request->method().' '.$request->path();

        return in_array($route, self::READS, true) ? 'boxes_read'
            : (in_array($route, self::WRITES, true) ? 'boxes_write' : null);
    }

    public function authorize(Request $request): void
    {
        $route = $request->method().' '.$request->path();
        $permissions = match ($route) {
            'GET api/get/shown/boxes' => ['Boxes Section', 'Daily Boxes', 'Checks', 'Sales', 'Goal Creation'],
            'GET api/get/hidden/boxes', 'GET api/all/box/logs', 'POST api/box/logs/data', 'POST api/box/logs/report' => ['Boxes Section', 'Daily Boxes'],
            default => ['Boxes Section'],
        };
        if (self::action($request) === null
            || app(CheckPermission::class)->handle($request, fn () => response('', 204), ...$permissions)->getStatusCode() !== 204) {
            throw new TenantAccessDenied('boxes_permission_required');
        }
    }
}
