<?php

namespace App\Services\Platform;

use App\Http\Middleware\CheckPermission;
use App\Tenancy\TenantAccessDenied;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;

/** Explicit inventory contracts; legacy media/export/provider paths stay closed. */
final class InventoryWorkspace
{
    public const READS = ['GET api/get/products/list', 'GET api/get/deleted/products', 'GET api/get/product/size-options',
        'POST api/get/product/details', 'POST api/product/stock/movements', 'POST api/product/inventory/summary',
        'GET api/product/stock/negative', 'GET api/product/assembly/recipes', 'GET api/product/assembly/operations',
        'GET api/product/assembly/products', 'GET api/products/quick-edit', 'GET api/stock/size-option-presets',
        'GET api/store/sections', 'GET api/products/by/location', 'GET api/product/tags', 'GET api/products/by/tag',
        'GET api/get/unarchived/closeouts', 'GET api/get/archived/closeouts', 'GET api/get/all/combinations',
        'POST api/search/products/by/name', 'GET api/product/inventory/missing-sales-cost',
        'GET api/get/all/categories', 'GET api/get/all/subcategories', 'GET api/get/all/projects',
        'GET api/offer/packages', 'GET api/offer/packages/show', 'GET api/products/export-csv', 'POST api/products/import-csv/preview', 'GET api/products/images-zip-exports', 'GET api/products/images-zip-exports/latest'];

    public const WRITES = ['POST api/create/product', 'POST api/update/product/full', 'POST api/edit/product', 'POST api/delete/products',
        'POST api/product/sale-status', 'POST api/product/stock/adjust', 'POST api/product/inventory/revalue',
        'POST api/product/inventory/initialize-cost', 'POST api/product/inventory/initialize-sales-cost', 'POST api/product/cost-price',
        'POST api/product/assembly/execute', 'POST api/product/assembly/disassemble',
        'POST api/products/quick-edit/update', 'POST api/products/quick-edit/price', 'POST api/products/quick-edit/mark',
        'PUT api/stock/size-option-presets', 'POST api/store/sections', 'POST api/store/sections/update',
        'POST api/store/sections/deactivate', 'POST api/store/sections/delete', 'POST api/products/location/move',
        'POST api/products/location/swap', 'POST api/product/tags', 'POST api/product/tags/update',
        'POST api/product/tags/deactivate', 'POST api/product/tags/attach', 'POST api/product/tags/detach',
        'POST api/add/product/to/closeouts', 'POST api/archive/closeout', 'POST api/add/combination',
        'POST api/offer/packages', 'POST api/offer/packages/update', 'POST api/offer/packages/delete', 'POST api/products/import-csv', 'POST api/products/images-zip-exports'];

    public static function action(Request $request): ?string
    {
        $route = $request->method().' '.$request->path();

        return (in_array($route, self::READS, true) || preg_match('~^GET api/products/images-zip-exports/[1-9][0-9]{0,17}(?:/download)?$~D', $route)) ? 'inventory_read'
            : (in_array($route, self::WRITES, true) || preg_match('~^DELETE api/products/images-zip-exports/[1-9][0-9]{0,17}$~D', $route) ? 'inventory_write' : null);
    }

    public function authorize(Request $request): void
    {
        $path = $request->path();
        if (in_array($path, ['api/create/product', 'api/update/product/full', 'api/edit/product'], true)
            && array_intersect(array_keys($request->all()), ['minimum_sale_quantity', 'retail_enabled', 'wholesale_enabled',
                'wholesale_min_quantity', 'wholesale_eligibility']) !== []
            && (app(TenantContext::class)->membership()?->role !== 'owner' || $request->user()?->type !== 'admin')) {
            throw new TenantAccessDenied('store_owner_required');
        }
        // Existing shared form lookups contain category/project names only.
        if ($request->isMethod('get') && in_array($path,
            ['api/get/all/categories', 'api/get/all/subcategories', 'api/get/all/projects'], true)) {
            return;
        }
        $permissions = match (true) {
            $path === 'api/product/stock/adjust' => ['Adjust Stock'],
            in_array($path, ['api/product/inventory/revalue', 'api/product/inventory/initialize-cost',
                'api/product/inventory/initialize-sales-cost', 'api/product/inventory/missing-sales-cost', 'api/product/cost-price'], true) => ['Adjust Inventory Cost'],
            str_starts_with($path, 'api/products/quick-edit') => ['Stock', 'Product Quick Edit'],
            str_starts_with($path, 'api/store/sections') || str_starts_with($path, 'api/products/location/')
                || in_array($path, ['api/stock/size-option-presets', 'api/products/by/location'], true) => ['Stock', 'Stock Inventory Settings'],
            default => ['Stock'],
        };
        if (self::action($request) === null
            || app(CheckPermission::class)->handle($request, fn () => response('', 204), ...$permissions)->getStatusCode() !== 204) {
            throw new TenantAccessDenied('inventory_permission_required');
        }
    }

    public static function upload(Request $request): bool
    {
        return in_array($request->method().' '.$request->path(), ['POST api/create/product', 'POST api/update/product/full', 'POST api/offer/packages', 'POST api/offer/packages/update', 'POST api/products/import-csv', 'POST api/products/import-csv/preview'], true);
    }
}
