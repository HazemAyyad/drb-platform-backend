<?php

namespace App\Services\Platform;

use App\Tenancy\TenantAccessDenied;
use Illuminate\Http\Request;

/** Admin reports and bookkeeping keep the original controller calculations. */
final class ReportsWorkspace
{
    public const READS = ['GET api/admin/accounting-reports/sales', 'GET api/admin/accounting-reports/sales-profit',
        'GET api/admin/accounting-reports/account-statement/people', 'GET api/admin/accounting-reports/account-statement',
        'GET api/admin/accounting-reports/sales-purchases-expenses', 'GET api/admin/accounting-reports/expenses',
        'GET api/admin/accounting-reports/expenses-summary', 'GET api/admin/accounting-reports/income',
        'GET api/get/all/report/information', 'POST api/get/reprot/by/type', 'GET api/admin/reports/sales',
        'GET api/admin/reports/analytics', 'GET api/admin/reports/data', 'GET api/admin/reports/people',
        'GET api/admin/accounting/accounts', 'GET api/admin/accounting/periods', 'GET api/admin/accounting/journal',
        'GET api/admin/accounting/trial-balance', 'GET api/admin/accounting/general-ledger',
        'GET api/admin/accounting/income-statement', 'GET api/admin/accounting/balance-sheet',
        'GET api/admin/accounting/cash-flow', 'GET api/admin/accounting/aging', 'GET api/admin/accounting/quality',
        'GET api/admin/accounting/reconciliation'];

    public const WRITES = ['POST api/admin/accounting/accounts', 'POST api/admin/accounting/periods', 'POST api/admin/accounting/journal'];

    public static function action(Request $request): ?string
    {
        $route = $request->method().' '.$request->path();
        if (in_array($route, self::READS, true)
            || preg_match('~^GET api/admin/accounting-reports/movement/(?:journal|expense|project|depreciation)/[1-9][0-9]{0,17}$~D', $route)) {
            return 'reports_read';
        }
        if (in_array($route, self::WRITES, true)
            || preg_match('~^(?:PUT api/admin/accounting/accounts/[1-9][0-9]{0,17}|POST api/admin/accounting/(?:periods/[1-9][0-9]{0,17}/close|journal/[1-9][0-9]{0,17}/reverse))$~D', $route)) {
            return 'reports_write';
        }

        return null;
    }

    public function authorize(Request $request): void
    {
        if ($request->user()?->type !== 'admin') {
            throw new TenantAccessDenied('admin_report_permission_required');
        }
    }
}
