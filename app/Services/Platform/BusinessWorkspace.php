<?php

namespace App\Services\Platform;

use App\Http\Middleware\CheckPermission;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Http\Request;

final class BusinessWorkspace
{
    public const ROUTES = [
        'POST api/create/project' => ['Projects and Purchases Management'],
        'POST api/show/project' => ['Projects and Purchases Management'],
        'GET api/ongoing/project' => ['Projects and Purchases Management'],
        'GET api/completed/project' => ['Projects and Purchases Management'],
        'POST api/edit/project' => ['Projects and Purchases Management'],
        'POST api/complete/a/project' => ['Projects and Purchases Management'],
        'POST api/project/sales' => ['Projects and Purchases Management'],
        'POST api/add/product/to/project' => ['Projects and Purchases Management'],
        'GET api/all/partners' => ['Projects and Purchases Management'],
        'POST api/add/project/expense' => ['Projects and Purchases Management'],
        'POST api/get/project/expenses' => ['Projects and Purchases Management'],
        'POST api/add/followup' => ['Follow-up Section'],
        'GET api/get/initial/followups' => ['Follow-up Section'],
        'GET api/get/inform/person/followups' => ['Follow-up Section'],
        'GET api/get/finish/and/agreement/followups' => ['Follow-up Section'],
        'GET api/get/archived/followups' => ['Follow-up Section'],
        'GET api/get/delivered/followups' => ['Follow-up Section'],
        'GET api/get/deleted/followups' => ['Follow-up Section'],
        'GET api/canceled/followup' => ['Follow-up Section'],
        'POST api/cancel/followup' => ['Follow-up Section'],
        'POST api/delete/followup' => ['Follow-up Section'],
        'POST api/update/followup' => ['Follow-up Section'],
        'POST api/show/followup' => ['Follow-up Section'],
        'POST api/update/followup/step/three' => ['Follow-up Section'],
        'POST api/followup/store/customer' => ['Follow-up Section'],
        'POST api/add/goal' => ['Goal Creation'],
        'POST api/show/goal' => ['Goal Creation'],
        'GET api/get/all/goals' => ['Goal Creation'],
        'POST api/cancel/goal' => ['Goal Creation'],
        'POST api/transfer/goal' => ['Goal Creation'],
        'POST api/edit/goal' => ['Goal Creation'],
        'POST api/share/goal' => ['Goal Creation'],
        'POST api/recalculate/goal' => ['Goal Creation'],
        'POST api/delete/goal' => ['Goal Creation'],
    ];

    public const POST_READS = [
        'POST api/get/project/expenses',
        'POST api/project/sales',
        'POST api/show/followup',
        'POST api/show/goal',
        'POST api/show/project',
    ];

    public static function action(Request $request): ?string
    {
        $route = $request->method().' '.$request->path();
        if (! isset(self::ROUTES[$route])) {
            return null;
        }

        return $request->isMethod('GET') || in_array($route, self::POST_READS, true) ? 'business_read' : 'business_write';
    }

    public function authorize(Request $request): void
    {
        $permissions = self::ROUTES[$request->method().' '.$request->path()] ?? [];
        if (! $permissions || app(CheckPermission::class)->handle($request, fn () => response('', 204), ...$permissions)->getStatusCode() !== 204) {
            throw new TenantAccessDenied('business_permission_required');
        }
    }

    public static function upload(Request $request): bool
    {
        return $request->isMethod('POST') && in_array($request->path(), ['api/create/project', 'api/edit/project'], true);
    }
}
