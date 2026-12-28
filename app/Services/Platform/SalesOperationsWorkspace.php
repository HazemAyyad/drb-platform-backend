<?php

namespace App\Services\Platform;

use Illuminate\Http\Request;

/** Same sales services and math as legacy; only explicit selected-store contracts. */
final class SalesOperationsWorkspace
{
    public const READS = ['GET api/shiply/address-options','POST api/shiply/calculate-delivery-fee','GET api/shiply/print-parcel',
        'GET api/show/instant/sale', 'GET api/show/profit/sale',
        'POST api/get/product/projects', 'POST api/get/subsales', 'POST api/get/instant/sale/invoice',
        'GET api/instant/sale/customer-product-prices',
        'POST api/products/paste-suggestions',
        'POST api/products/sentence-transcription',
        'GET api/suspended/instant/sales', 'GET api/suspended/instant/sale', 'GET api/suspended/instant/sale/history',
        'GET api/sales/daily-sessions/open', 'GET api/sales/daily-sessions/today-overview', 'GET api/sales/daily-sessions',
        'GET api/sales/daily-reopen/pending',
        'GET api/sales/returns/people', 'GET api/sales/returns/available-items', 'GET api/sales/returns', 'GET api/sales/return',
        'GET api/sales/orders', 'GET api/sales/order', 'GET api/sales/order/delete-preview', 'GET api/sales/order/statement',
        'POST api/sales/order/check-stock', 'POST api/sales/order/stock-availability',
        'GET api/partner/addresses', 'GET api/cities', 'GET api/delivery/companies', 'GET api/all/customers', 'GET api/all/sellers',
    ];

    public const WRITES = [
        'POST api/create/instant/sale', 'POST api/edit/instant/sale', 'POST api/cancel/instant/sale',
        'POST api/products/paste-alias',
        'POST api/create/profit/sale', 'POST api/edit/profit/sale', 'POST api/cancel/profit/sale',
        'POST api/suspended/instant/sale', 'POST api/suspended/instant/sale/note',
        'POST api/suspended/instant/sale/complete', 'POST api/suspended/instant/sale/cancel',
        'POST api/sales/daily-session/open',
        'POST api/sales/daily-closing/request', 'POST api/sales/daily-closing/direct',
        'POST api/sales/daily-closing/approve', 'POST api/sales/daily-closing/reject', 'POST api/sales/daily-closing/correct-transfer',
        'POST api/sales/daily-reopen/request', 'POST api/sales/daily-reopen/approve', 'POST api/sales/daily-reopen/reject',
        'POST api/sales/cancellation/request', 'POST api/sales/cancellation/approve', 'POST api/sales/cancellation/reject',
        'POST api/sales/return', 'PUT api/sales/return', 'POST api/sales/return/cancel',
        'POST api/sales/order', 'POST api/sales/order/update', 'POST api/sales/order/confirm', 'POST api/sales/order/ready',
        'POST api/sales/order/cancel', 'POST api/sales/order/delete', 'POST api/sales/order/note', 'POST api/sales/order/revert',
        'POST api/sales/order/postpone', 'POST api/sales/order/handover', 'POST api/sales/order/deliver', 'POST api/sales/order/settle',
        'POST api/sales/order/archive', 'POST api/sales/order/media', 'POST api/sales/order/partial-deliver', 'POST api/sales/order/follow-up',
        'POST api/sales/order/partial-return', 'POST api/sales/order/alternative-return', 'POST api/sales/order/mark-stuck',
        'POST api/sales/order/resolve-stuck', 'POST api/sales/orders/bulk-status',
        'POST api/partner/address', 'POST api/partner/address/update', 'POST api/partner/address/delete',
    ];

    public static function action(Request $request): ?string
    {
        $route = $request->method().' '.$request->path();
        if (in_array($route, self::READS, true)
            || preg_match('~^GET api/sales/daily-sessions/[1-9][0-9]{0,17}(?:/close-payload)?$~D', $route)) {
            return 'sales_read';
        }

        return in_array($route, self::WRITES, true) ? 'sales_write' : null;
    }

    public static function upload(Request $request): bool
    {
        if ($request->isMethod('POST') && $request->path() === 'api/products/sentence-transcription') {
            return true;
        }

        return in_array($request->method().' '.$request->path(), ['POST api/create/profit/sale', 'POST api/edit/profit/sale',
            'POST api/sales/order', 'POST api/sales/order/update', 'POST api/sales/order/note', 'POST api/sales/order/media'], true);
    }
}
