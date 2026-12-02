<?php

namespace App\Services\Platform;

use App\Http\Middleware\CheckPermission;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Http\Request;

/** Existing sales screen reads, executed only inside the selected tenant. */
final class SalesReadWorkspace
{
    public const ROUTES = [
        'GET api/all/instant/sales',
        'GET api/all/profit/sales',
        'GET api/sales/daily-session/current',
        'GET api/sales/daily-closing/pending',
        'GET api/sales/cancellation/pending',
        'GET api/suspended/instant/sales/count',
        'GET api/ongoing/project',
        'GET api/all/products',
        'GET api/offer/packages/for-sale',
    ];

    public static function matches(Request $request): bool
    {
        return in_array($request->method().' '.$request->path(), self::ROUTES, true);
    }

    public function authorize(Request $request): void
    {
        if (! self::matches($request) && SalesOperationsWorkspace::action($request) === null) {
            throw new TenantAccessDenied('sales_read_route_required');
        }
        $response = app(CheckPermission::class)->handle($request, fn () => response('', 204), 'Sales');
        if ($response->getStatusCode() !== 204) {
            throw new TenantAccessDenied('sales_permission_required');
        }
    }
}
