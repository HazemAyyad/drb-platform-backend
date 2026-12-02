<?php

namespace App\Services\Platform;

use App\Http\Middleware\CheckPermission;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Http\Request;

/** Existing purchasing math behind explicit selected-store contracts. */
final class PurchasesWorkspace
{
    public const READS = ['GET api/purchase/products/quick-create-options', 'GET api/purchase/account/open-bills',
        'GET api/purchase/timeline', 'GET api/purchase/price-intelligence', 'GET api/purchase/amanat',
        'GET api/purchase/discrepancies', 'GET api/unfinished/bills', 'POST api/get/bill/details',
        'GET api/unmatched/bills', 'GET api/securities/bills', 'GET api/finished/bills', 'GET api/archived/bills',
        'POST api/bill/report', 'GET api/purchase/returns', 'GET api/purchase/returns/returnable-bills',
        'GET api/purchase/returns/direct-options'];

    public const WRITES = ['POST api/add/bill', 'POST api/purchase/products/quick-create',
        'POST api/purchase/products/variants', 'POST api/purchase/products/create-full', 'POST api/purchase/receive',
        'POST api/purchase/update-draft', 'POST api/purchase/delete-draft', 'POST api/purchase/purge',
        'POST api/purchase/finalize', 'POST api/purchase/payment', 'POST api/purchase/account/payment',
        'POST api/purchase/attachments', 'POST api/purchase/amanat/purchase', 'POST api/purchase/amanat/return',
        'POST api/purchase/issue/resolve', 'POST api/change/product/status', 'POST api/deliver/one/product',
        'POST api/purchase/extra/products', 'POST api/purchase/new/price', 'POST api/cancel/bill',
        'POST api/add/quantity/bill', 'POST api/purchase/returns'];

    public static function action(Request $request): ?string
    {
        $route = $request->method().' '.$request->path();
        if (in_array($route, self::READS, true)
            || preg_match('~^GET api/purchase/returns/(?:bills/[1-9][0-9]{0,17}/available-items|[1-9][0-9]{0,17}(?:/print)?)$~D', $route)) {
            return 'purchases_read';
        }
        if (in_array($route, self::WRITES, true)
            || preg_match('~^(?:(?:PUT|DELETE) api/purchase/returns/[1-9][0-9]{0,17}|POST api/purchase/returns/[1-9][0-9]{0,17}/(?:confirm|deliver|settle|cancel|attachments))$~D', $route)) {
            return 'purchases_write';
        }

        return null;
    }

    public function authorize(Request $request): void
    {
        if (app(CheckPermission::class)->handle($request, fn () => response('', 204), 'Manage Purchases', 'Purchasing Section')->getStatusCode() !== 204
            || ($request->path() === 'api/purchase/purge'
                && app(CheckPermission::class)->handle($request, fn () => response('', 204), 'Delete Purchase Invoices')->getStatusCode() !== 204)) {
            throw new TenantAccessDenied('purchases_permission_required');
        }
    }

    public static function upload(Request $request): bool
    {
        return in_array($request->method().' '.$request->path(), ['POST api/purchase/products/create-full',
            'POST api/purchase/payment', 'POST api/purchase/account/payment', 'POST api/purchase/attachments'], true)
            || (bool) preg_match('~^POST api/purchase/returns/[1-9][0-9]{0,17}/attachments$~D', $request->method().' '.$request->path());
    }
}
