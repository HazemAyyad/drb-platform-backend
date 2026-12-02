<?php

namespace App\Services\Platform;

use App\Http\Middleware\CheckPermission;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Http\Request;

/** Financial contracts keep the original granular permissions and calculations. */
final class FinanceWorkspace
{
    public const ROUTES = [
        'POST api/add/asset' => ['Financial Assets Manage'],
        'GET api/get/all/assets' => ['Financial Assets View'],
        'POST api/depreciate/all/assets' => ['Financial Assets Depreciate'],
        'GET api/assets/depreciation/preview' => ['Financial Assets Depreciate'],
        'POST api/show/asset' => ['Financial Assets View'],
        'POST api/edit/asset' => ['Financial Assets Manage'],
        'POST api/delete/asset' => ['Financial Assets Delete'],
        'POST api/depreciate/one/asset' => ['Financial Assets Depreciate'],
        'GET api/get/all/asset/logs' => ['Financial Assets View'],
        'POST api/get/asset/logs' => ['Financial Assets View'],
        'GET api/get/all/asset/logs/report' => ['Financial Assets Reports'],
        'GET api/expenses/available-boxes' => ['Financial Expenses Create'],
        'GET api/expenses/report' => ['Financial Expenses Reports'],
        'GET api/expenses/report/export/{format}' => ['Financial Expenses Reports'],
        'POST api/store/expense' => ['Financial Expenses Create'],
        'GET api/get/all/expenses' => ['Financial Expenses View'],
        'POST api/show/expense' => ['Financial Expenses View'],
        'POST api/edit/expense' => ['Financial Expenses Edit'],
        'POST api/store/destruction' => ['Financial Destructions Manage'],
        'POST api/store/destructions/batch' => ['Financial Destructions Manage'],
        'GET api/destructions/cost-layers' => ['Financial Destructions Manage'],
        'GET api/get/all/destructions' => ['Financial Destructions View'],
        'POST api/show/destruction' => ['Financial Destructions View'],
        'POST api/edit/destruction' => ['Financial Destructions Manage'],
        'POST api/store/treasury' => ['Financial Official Papers Manage'],
        'GET api/get/all/treasuries' => ['Financial Official Papers View'],
        'POST api/cancel/treasury' => ['Financial Official Papers Delete'],
        'POST api/store/file-box' => ['Financial Official Papers Manage'],
        'GET api/all/file-boxes' => ['Financial Official Papers View'],
        'POST api/file-box/details' => ['Financial Official Papers View'],
        'POST api/cancel/file-box' => ['Financial Official Papers Delete'],
        'POST api/store/file' => ['Financial Official Papers Manage'],
        'POST api/delete/file' => ['Financial Official Papers Delete'],
        'GET api/get/all/files' => ['Financial Official Papers View'],
        'POST api/file/papers' => ['Financial Official Papers View'],
        'POST api/store/picture' => ['Financial Official Papers Manage'],
        'GET api/get/all/pictures' => ['Financial Official Papers View'],
        'POST api/show/picture' => ['Financial Official Papers View'],
        'POST api/edit/picture' => ['Financial Official Papers Manage'],
        'POST api/delete/picture' => ['Financial Official Papers Delete'],
        'POST api/store/paper' => ['Financial Official Papers Manage'],
        'GET api/get/all/papers' => ['Financial Official Papers View'],
        'POST api/cancel/paper' => ['Financial Official Papers Delete'],
        'POST api/get/paper/details' => ['Financial Official Papers View'],
        'POST api/edit/paper' => ['Financial Official Papers Manage'],
        'POST api/show/debt' => ['Debts'],
        'GET api/total/debts/owed/to/us' => ['Debts'],
        'GET api/total/debts/we/owe' => ['Debts'],
        'GET api/get/debts/we/owe' => ['Debts'],
        'GET api/get/debts/owed/to/us' => ['Debts'],
        'POST api/person/debts' => ['Debts'],
        'POST api/get/debts/reports' => ['Debts'],
        'GET api/debt-ledger/summary' => ['Debts'],
        'GET api/debt-ledger/people' => ['Debts'],
        'GET api/debt-ledger/people-picker' => ['Debts'],
        'GET api/debt-ledger/categories' => ['Debts'],
        'POST api/debt-ledger/categories' => ['Debts'],
        'POST api/debt-ledger/categories/{id}/update' => ['Debts'],
        'POST api/debt-ledger/categories/{id}/delete' => ['Debts'],
        'GET api/debt-ledger/person' => ['Debts'],
        'POST api/debt-ledger/person/meta' => ['Debts'],
        'POST api/debt-ledger/person/share-link' => ['Debts'],
        'GET api/debt-ledger/person/archive' => ['Debts'],
        'GET api/debt-ledger/person/deleted' => ['Debts'],
        'POST api/debt-ledger/transactions/archive' => ['Debts'],
        'POST api/debt-ledger/transactions/restore' => ['Debts'],
        'POST api/debt-ledger/transaction' => ['Debts'],
        'GET api/debt-ledger/transaction/{id}' => ['Debts'],
        'GET api/debt-ledger/transaction/{id}/activity' => ['Debts'],
        'GET api/debt-ledger/person/activity' => ['Debts'],
        'POST api/debt-ledger/transaction/{id}/update' => ['Debts'],
        'POST api/debt-ledger/transaction/{id}/archive' => ['Debts'],
        'POST api/debt-ledger/transaction/{id}/delete' => ['Debts'],
        'POST api/debt-ledger/person/report' => ['Debts'],
    ];

    public const POST_READS = [
        'POST api/debt-ledger/person/report',
        'POST api/file-box/details',
        'POST api/file/papers',
        'POST api/get/asset/logs',
        'POST api/get/debts/reports',
        'POST api/get/paper/details',
        'POST api/person/debts',
        'POST api/show/asset',
        'POST api/show/debt',
        'POST api/show/destruction',
        'POST api/show/expense',
        'POST api/show/picture',
    ];

    public static function definition(Request $request): ?array
    {
        $route = $request->method().' '.$request->path();
        foreach (self::ROUTES as $pattern => $permissions) {
            $regex = '~^'.str_replace(['\{id\}', '\{format\}'], ['[1-9][0-9]{0,17}', '(?:pdf|xlsx|csv|data)'], preg_quote($pattern, '~')).'$~D';
            if (preg_match($regex, $route)) {
                return ['permissions' => $permissions, 'write' => ! $request->isMethod('GET') && ! in_array($pattern, self::POST_READS, true)];
            }
        }

        return null;
    }

    public static function action(Request $request): ?string
    {
        $definition = self::definition($request);

        return $definition ? ($definition['write'] ? 'finance_write' : 'finance_read') : null;
    }

    public function authorize(Request $request): void
    {
        $definition = self::definition($request);
        if (! $definition || app(CheckPermission::class)->handle($request, fn () => response('', 204), ...$definition['permissions'])->getStatusCode() !== 204) {
            throw new TenantAccessDenied('finance_permission_required');
        }
    }

    public static function upload(Request $request): bool
    {
        return $request->isMethod('POST') && (in_array($request->path(), ['api/store/expense', 'api/edit/expense',
            'api/add/asset', 'api/edit/asset', 'api/store/destruction', 'api/edit/destruction', 'api/store/destructions/batch',
            'api/store/picture', 'api/edit/picture', 'api/store/paper', 'api/edit/paper', 'api/debt-ledger/transaction'], true)
            || preg_match('~^api/debt-ledger/transaction/[1-9][0-9]{0,17}/update$~D', $request->path()));
    }
}
