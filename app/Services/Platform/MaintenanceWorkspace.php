<?php

namespace App\Services\Platform;

use App\Http\Middleware\CheckPermission;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Http\Request;

final class MaintenanceWorkspace
{
    public const READS = ['GET api/get/new/maintenances', 'GET api/get/ongoing/maintenances', 'GET api/get/ready/maintenances',
        'GET api/get/delivered/maintenances', 'GET api/get/archived/maintenances', 'POST api/show/maintenance',
        'POST api/maintenance/activity-log', 'POST api/maintenance/invoice', 'POST api/maintenance/invoice/pdf',
        'GET api/maintenance/services', 'GET api/maintenance/services/search', 'POST api/maintenance/daily-box',
        'GET api/maintenance/daily-session/current', 'GET api/maintenance/daily-sessions/open',
        'GET api/maintenance/daily-sessions', 'GET api/maintenance/daily-closing/pending'];

    public const WRITES = ['POST api/add/maintenance', 'POST api/change/maintenance/to/ongoing',
        'POST api/change/maintenance/to/ready', 'POST api/change/maintenance/to/delivered', 'POST api/delete/maintenance',
        'POST api/change/maintenance/status', 'POST api/maintenance/sync/products', 'POST api/maintenance/deliver',
        'POST api/maintenance/payment', 'POST api/maintenance/services', 'POST api/maintenance/daily-session/open',
        'POST api/maintenance/daily-session/request-closing', 'POST api/maintenance/daily-closing/direct',
        'POST api/maintenance/daily-closing/approve', 'POST api/maintenance/daily-closing/reject'];

    public static function action(Request $request): ?string
    {
        $route = $request->method().' '.$request->path();
        if (in_array($route, self::READS, true)
            || preg_match('~^GET api/maintenance/(?:services|daily-sessions)/[1-9][0-9]{0,17}$~D', $route)) {
            return 'maintenance_read';
        }

        return in_array($route, self::WRITES, true)
            || preg_match('~^(?:POST|DELETE) api/maintenance/services/[1-9][0-9]{0,17}$~D', $route) ? 'maintenance_write' : null;
    }

    public function authorize(Request $request): void
    {
        if (app(CheckPermission::class)->handle($request, fn () => response('', 204), 'Maintenance')->getStatusCode() !== 204) {
            throw new TenantAccessDenied('maintenance_permission_required');
        }
        if (($request->path() === 'api/maintenance/services' && $request->isMethod('POST')
                || preg_match('~^api/maintenance/services/[1-9][0-9]{0,17}$~D', $request->path()))
            && app(CheckPermission::class)->handle($request, fn () => response('', 204), 'Maintenance Services Settings')->getStatusCode() !== 204) {
            throw new TenantAccessDenied('maintenance_settings_permission_required');
        }
    }

    public static function upload(Request $request): bool
    {
        return $request->isMethod('POST') && (in_array($request->path(), ['api/add/maintenance',
            'api/change/maintenance/status', 'api/change/maintenance/to/ongoing', 'api/change/maintenance/to/ready',
            'api/change/maintenance/to/delivered', 'api/maintenance/services'], true)
            || preg_match('~^api/maintenance/services/[1-9][0-9]{0,17}$~D', $request->path()));
    }
}
