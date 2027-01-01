<?php

namespace App\Services\Platform;

use App\Http\Middleware\CheckPermission;
use App\Tenancy\TenantAccessDenied;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class ActivityAccess
{
    private const CASHIER = [
        'supermarket' => [
            'GET overview', 'GET products', 'GET invoices',
            'POST open', 'POST close', 'POST hold', 'POST discard', 'POST sale', 'POST return',
        ],
        'restaurant' => [
            'GET menu', 'GET tables', 'GET orders', 'GET kitchen',
            'POST reserve', 'POST send', 'POST transfer', 'POST cancel', 'POST pay', 'POST deliver',
        ],
    ];

    public static function authorize(Request $request, TenantContext $context, string $workspace): void
    {
        if ($context->support() || StoreActivity::workspace($context->store()) !== $workspace) {
            throw new TenantAccessDenied($workspace.'_access_denied');
        }
        $role = $context->membership()->role;
        $user = $request->user();
        if (in_array($role, ['owner', 'manager'], true) && $user?->type === 'admin') {
            return;
        }
        if ($role === 'employee' && $user?->type === 'employee') {
            $response = app(CheckPermission::class)->handle($request, fn () => response('', 204), 'Sales');
            if ($response->getStatusCode() === 204) {
                $action = $request->method().' '.Str::afterLast($request->path(), '/');
                if (in_array($action, self::CASHIER[$workspace], true)) {
                    return;
                }
                throw new TenantAccessDenied('activity_manager_permission_required');
            }
        }
        throw new TenantAccessDenied('activity_sales_permission_required');
    }

    public static function response(array $data, TenantContext $context): \Illuminate\Http\JsonResponse
    {
        $response = response()->json($data);
        if ($context->membership()->role !== 'employee') {
            return $response;
        }
        $filtered = function (array $rows) use (&$filtered): array {
            unset($rows['cost_minor']);
            foreach ($rows as &$row) {
                if (is_array($row)) {
                    $row = $filtered($row);
                }
            }

            return $rows;
        };

        return $response->setData($filtered($response->getData(true)));
    }
}
