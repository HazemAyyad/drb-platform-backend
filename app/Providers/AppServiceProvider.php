<?php

namespace App\Providers;

use App\Models\Asset;
use App\Models\AssetLog;
use App\Models\BoxLog;
use App\Models\Category;
use App\Models\DebtTransaction;
use App\Models\EmployeeAdvanceApplication;
use App\Models\EmployeeOrder;
use App\Models\Expense;
use App\Models\Image3dProduct;
use App\Models\IncomingCheck;
use App\Models\InstantSale;
use App\Models\InventoryAdjustment;
use App\Models\MaintenancePayment;
use App\Models\NormalImageProduct;
use App\Models\OutgoingCheck;
use App\Models\OutgoingCheckSettlement;
use App\Models\Product;
use App\Models\ProfitSale;
use App\Models\ProjectExpense;
use App\Models\PurchasePayment;
use App\Models\PurchaseReceipt;
use App\Models\PurchaseReceiptItem;
use App\Models\ReturnModel;
use App\Models\SalaryPaymentItem;
use App\Models\SalesOrder;
use App\Models\SalesOrderSettlement;
use App\Models\SalesReturn;
use App\Models\SizeColor;
use App\Models\SubCategory;
use App\Models\SubCategoryProduct;
use App\Models\ViewImageProduct;
use App\Observers\AccountingProjectionObserver;
use App\Observers\BoxMovementNotificationObserver;
use App\Observers\MetaCatalogHierarchyObserver;
use App\Observers\ProductImageMetaCatalogObserver;
use App\Observers\ProductMetaCatalogObserver;
use App\Observers\SizeColorMetaCatalogObserver;
use App\Services\OnlineStore\StorefrontReadBatch;
use App\Services\OnlineStore\StorefrontSalePolicy;
use App\Services\PartyAccountingTimelineService;
use App\Services\Storefront\CustomerAccountContext;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        if (config('platform.mode') === 'platform' && ! $this->app->runningInConsole()
            && ! $this->app->bound('db.connector.mysql')) {
            $this->app->bind('db.connector.mysql', \App\Tenancy\MeasuredMySqlConnector::class);
            $this->app['events']->listen(\Illuminate\Foundation\Http\Events\RequestHandled::class,
                [\App\Tenancy\MeasuredMySqlConnector::class, 'report']);
        }
        // A request/job-scoped queue prevents recursion and never leaks timeline
        // reprojection state across concurrent requests or Octane workers.
        $this->app->scoped(PartyAccountingTimelineService::class);
        $this->app->scoped(\App\Services\InventoryLocationService::class);
        $this->app->scoped(StorefrontReadBatch::class);
        $this->app->scoped(CustomerAccountContext::class);
        $this->app->scoped(StorefrontSalePolicy::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        BoxLog::observe(BoxMovementNotificationObserver::class);
        Product::observe(ProductMetaCatalogObserver::class);
        SizeColor::observe(SizeColorMetaCatalogObserver::class);
        NormalImageProduct::observe(ProductImageMetaCatalogObserver::class);
        ViewImageProduct::observe(ProductImageMetaCatalogObserver::class);
        Image3dProduct::observe(ProductImageMetaCatalogObserver::class);
        Category::observe(MetaCatalogHierarchyObserver::class);
        SubCategory::observe(MetaCatalogHierarchyObserver::class);
        SubCategoryProduct::observe(MetaCatalogHierarchyObserver::class);

        foreach ([
            InstantSale::class,
            MaintenancePayment::class,
            InventoryAdjustment::class,
            ProfitSale::class,
            Expense::class,
            EmployeeOrder::class,
            EmployeeAdvanceApplication::class,
            SalaryPaymentItem::class,
            SalesReturn::class,
            PurchaseReceipt::class,
            PurchaseReceiptItem::class,
            PurchasePayment::class,
            ReturnModel::class,
            Asset::class,
            AssetLog::class,
            ProjectExpense::class,
            IncomingCheck::class,
            OutgoingCheck::class,
            OutgoingCheckSettlement::class,
            BoxLog::class,
            SalesOrder::class,
            SalesOrderSettlement::class,
            DebtTransaction::class,
        ] as $accountingSource) {
            $accountingSource::observe(AccountingProjectionObserver::class);
        }
    }
}
