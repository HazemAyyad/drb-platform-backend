<?php

namespace App\Services\Platform;

use App\Http\Middleware\CheckPermission;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Http\Request;

/** Original contact/product preferences and category management inside this shop. */
final class GeneralDataWorkspace
{
    public const ROUTES = [
        'GET api/banks' => ['Employees Section'],
        'POST api/banks' => ['Employees Section'],
        'POST api/banks/find-or-create' => ['Employees Section'],
        'POST api/create/person' => ['General Data', 'Data Completion', 'Sales', 'Maintenance'],
        'POST api/show/person' => ['General Data', 'Data Completion', 'Sales'],
        'POST api/cancel/customer' => ['General Data', 'Data Completion', 'Sales'],
        'POST api/restore/customer' => ['General Data', 'Data Completion', 'Sales'],
        'POST api/edit/person' => ['General Data', 'Data Completion', 'Sales'],
        'POST api/delete/person' => ['General Data', 'Data Completion', 'Sales'],
        'GET api/main/page/customers' => ['General Data', 'Data Completion', 'Sales'],
        'GET api/main/page/sellers' => ['General Data', 'Data Completion', 'Sales'],
        'GET api/main/page/incomplete/persons' => ['General Data', 'Data Completion', 'Sales'],
        'GET api/all/customers' => ['General Data', 'Debts', 'Checks', 'Maintenance', 'Follow-up Section', 'Goal Creation', 'Projects and Purchases Management', 'Sales'],
        'GET api/all/sellers' => ['General Data', 'Checks', 'Debts', 'Maintenance', 'Follow-up Section', 'Goal Creation', 'Projects and Purchases Management', 'Purchasing Section', 'Sales'],
        'GET api/person-product-settings' => ['General Data', 'Sales'],
        'POST api/person-product-settings' => ['General Data', 'Sales'],
        'POST api/person-product-settings/delete' => ['General Data', 'Sales'],
        'GET api/person/profile' => ['General Data', 'Sales'],
        'GET api/person/profile/product-history' => ['General Data', 'Sales'],
        'GET api/admin/categories' => ['Stock Inventory Settings'],
        'POST api/admin/category/store' => ['Stock Inventory Settings'],
        'POST api/admin/category/update' => ['Stock Inventory Settings'],
        'POST api/admin/category/toggle-status' => ['Stock Inventory Settings'],
        'POST api/admin/subcategories/by-category' => ['Stock Inventory Settings'],
        'POST api/admin/subcategory/store' => ['Stock Inventory Settings'],
        'POST api/admin/subcategory/update' => ['Stock Inventory Settings'],
        'POST api/admin/subcategory/toggle-status' => ['Stock Inventory Settings'],
    ];

    public const POST_READS = ['POST api/show/person', 'POST api/admin/subcategories/by-category'];

    public static function action(Request $request): ?string
    {
        $route = $request->method().' '.$request->path();
        if (self::permissions($request) === []) {
            return null;
        }

        return $request->isMethod('GET') || in_array($route, self::POST_READS, true) ? 'general_data_read' : 'general_data_write';
    }

    public function authorize(Request $request): void
    {
        $permissions = self::permissions($request);
        if (! $permissions || app(CheckPermission::class)->handle($request, fn () => response('', 204), ...$permissions)->getStatusCode() !== 204) {
            throw new TenantAccessDenied('general_data_permission_required');
        }
    }

    private static function permissions(Request $request): array
    {
        $route = $request->method().' '.$request->path();
        if (preg_match('~^(?:PUT|DELETE) api/banks/[1-9][0-9]{0,17}$~D', $route)) {
            return ['Employees Section'];
        }

        return self::ROUTES[$route] ?? [];
    }

    public static function upload(Request $request): bool
    {
        return $request->isMethod('POST') && in_array($request->path(), ['api/create/person', 'api/edit/person', 'api/admin/category/store', 'api/admin/category/update', 'api/admin/subcategory/store', 'api/admin/subcategory/update'], true);
    }
}
