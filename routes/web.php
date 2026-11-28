<?php

use App\Http\Controllers\AccountingIntegrityWebController;
use App\Http\Controllers\API\FingerprintPushController;
use App\Http\Controllers\API\Products;
use App\Http\Controllers\DebtLedgerShareWebController;
use App\Http\Controllers\EmployeePointsCleanupWebController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\InventoryLegacyAuditWebController;
use App\Http\Controllers\Platform\PublicStoreController;
use App\Http\Controllers\PublicStoreProductController;
use App\Http\Controllers\PurchaseDataResetWebController;
use App\Http\Controllers\SecurityCenterWebController;
use App\Http\Controllers\StorefrontLinkManifestController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

require __DIR__.'/inventory-web.php';

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "web" middleware group. Make something great!
|
*/

Route::get('/', function () {
    return view('welcome');
});

Route::view('/privacy-policy', 'legal.privacy-policy')->name('privacy-policy');
Route::view('/data-deletion', 'legal.data-deletion')->name('data-deletion');

Route::get('/store/products/{product}', [PublicStoreProductController::class, 'show'])
    ->whereNumber('product')
    ->name('store.products.show');
Route::get('/s/{slug}/products/{listing}', [PublicStoreController::class, 'productLanding'])
    ->where(['slug' => '[a-z0-9][a-z0-9-]{0,79}', 'listing' => '[1-9][0-9]{0,15}'])
    ->withoutMiddleware([StartSession::class, ShareErrorsFromSession::class, PreventRequestForgery::class])
    ->name('platform.public.product');
Route::get('/.well-known/assetlinks.json', [StorefrontLinkManifestController::class, 'android'])
    ->name('store.links.android');
Route::get('/.well-known/apple-app-site-association', [StorefrontLinkManifestController::class, 'ios'])
    ->name('store.links.ios');
Route::get('/apple-app-site-association', [StorefrontLinkManifestController::class, 'ios']);

Route::get('/inventory/legacy-audit', [InventoryLegacyAuditWebController::class, 'index'])
    ->name('inventory.legacy-audit');
Route::get('/inventory/legacy-audit/export', [InventoryLegacyAuditWebController::class, 'export'])
    ->middleware('throttle:10,1')
    ->name('inventory.legacy-audit.export');
Route::get('/inventory/legacy-audit/review-workbook', [InventoryLegacyAuditWebController::class, 'exportReviewWorkbook'])
    ->middleware('throttle:10,1')
    ->name('inventory.legacy-audit.review-workbook');
Route::post('/inventory/legacy-audit/review-workbook/preview', [InventoryLegacyAuditWebController::class, 'previewReviewWorkbook'])
    ->middleware('throttle:10,1')
    ->name('inventory.legacy-audit.review-workbook.preview');
Route::post('/inventory/legacy-audit/review-workbook/apply', [InventoryLegacyAuditWebController::class, 'applyReviewWorkbook'])
    ->middleware('throttle:10,1')
    ->name('inventory.legacy-audit.review-workbook.apply');
Route::post('/inventory/legacy-audit/backfill-ready', [InventoryLegacyAuditWebController::class, 'applyReadyBatch'])
    ->middleware('throttle:10,1')
    ->name('inventory.legacy-audit.backfill-ready');
Route::post('/inventory/legacy-audit/reviewed-cost', [InventoryLegacyAuditWebController::class, 'applyReviewedCost'])
    ->middleware('throttle:10,1')
    ->name('inventory.legacy-audit.reviewed-cost');
Route::post('/inventory/legacy-audit/product-reference-batch', [InventoryLegacyAuditWebController::class, 'applyProductReferenceBatch'])
    ->middleware('throttle:10,1')
    ->name('inventory.legacy-audit.product-reference-batch');

/** مركز أمان الويب: مراقبة دخول التطبيق وإدارة حظر Laravel لعناوين IP */
Route::get('/security-center/login', [SecurityCenterWebController::class, 'loginForm'])->name('security-center.login');
Route::post('/security-center/login', [SecurityCenterWebController::class, 'login'])->middleware('throttle:5,1')->name('security-center.login.submit');
Route::middleware('security.center')->prefix('security-center')->name('security-center.')->group(function () {
    Route::get('/', [SecurityCenterWebController::class, 'index'])->name('index');
    Route::get('/employee-points', [EmployeePointsCleanupWebController::class, 'index'])
        ->name('employee-points.index');
    Route::delete('/employee-points/{employee}', [EmployeePointsCleanupWebController::class, 'deleteEmployee'])
        ->middleware('throttle:10,1')
        ->whereNumber('employee')
        ->name('employee-points.destroy');
    Route::delete('/employee-points', [EmployeePointsCleanupWebController::class, 'deleteAll'])
        ->middleware('throttle:2,1')
        ->name('employee-points.destroy-all');
    Route::get('/accounting', [AccountingIntegrityWebController::class, 'index'])->name('accounting.index');
    Route::get('/purchases/reset', [PurchaseDataResetWebController::class, 'index'])->name('purchase-reset.index');
    Route::post('/purchases/reset', [PurchaseDataResetWebController::class, 'destroy'])
        ->middleware('throttle:2,1')
        ->name('purchase-reset.destroy');
    Route::post('/purchases/reset/invoices/{bill}/delete', [PurchaseDataResetWebController::class, 'destroyInvoice'])
        ->whereNumber('bill')
        ->middleware('throttle:5,1')
        ->name('purchase-reset.invoices.destroy');
    Route::post('/accounting/inspect', [AccountingIntegrityWebController::class, 'inspect'])
        ->middleware('throttle:6,1')
        ->name('accounting.inspect');
    Route::post('/accounting/repair', [AccountingIntegrityWebController::class, 'repair'])
        ->middleware('throttle:2,1')
        ->name('accounting.repair');
    Route::post('/accounting/maintenance-prepayments/sync', [AccountingIntegrityWebController::class, 'syncMaintenancePrepayments'])
        ->middleware('throttle:2,1')
        ->name('accounting.maintenance-prepayments.sync');
    Route::post('/accounting/assets/depreciation/run', [AccountingIntegrityWebController::class, 'runAssetDepreciation'])
        ->middleware('throttle:1,1')
        ->name('accounting.assets.depreciation.run');
    Route::post('/accounting/debt-ledger/balances/repair', [AccountingIntegrityWebController::class, 'repairDebtLedgerBalances'])
        ->middleware('throttle:2,1')
        ->name('accounting.debt-ledger.balances.repair');
    Route::post('/blocks', [SecurityCenterWebController::class, 'block'])->name('blocks.store');
    Route::post('/blocks/{block}/unblock', [SecurityCenterWebController::class, 'unblock'])->whereNumber('block')->name('blocks.unblock');
    Route::post('/geolocation/refresh', [SecurityCenterWebController::class, 'refreshGeolocation'])->middleware('throttle:6,1')->name('geolocation.refresh');
    Route::post('/logout', [SecurityCenterWebController::class, 'logout'])->name('logout');
});

/** ZKTeco ADMS / Push (no CSRF — called by fingerprint device) */
Route::match(['GET', 'POST'], '/iclock/cdata', [FingerprintPushController::class, 'iclockCdata']);
Route::match(['GET', 'POST'], '/iclock/getrequest', [FingerprintPushController::class, 'iclockGetRequest']);
Route::match(['GET', 'POST'], '/iclock/devicecmd', [FingerprintPushController::class, 'iclockDevicecmd']);

Route::get('/debt-ledger/share/{token}', [DebtLedgerShareWebController::class, 'show'])
    ->name('debt-ledger.public-share');

Auth::routes(['register' => false]);

Route::get('/home', [HomeController::class, 'index'])->name('home');

Route::get('/store/shown/main/categories', [Products::class, 'storeShownMainCategories']);
Route::get('/store/unshown/main/categories', [Products::class, 'storeUnshownMainCategories']);
Route::get('/store/sub/categories', [Products::class, 'storeSubCategories']);
