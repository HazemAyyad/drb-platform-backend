<?php

namespace Tests\Feature\Phase9;

use App\Services\EmployeeTasks\EmployeeTaskPauseService;
use App\Services\FinancialAccountingReportService;
use App\Services\InventoryLocationService;
use App\Tenancy\Operations\TenantExecution;
use Illuminate\Support\Facades\DB;
use Tests\Support\Phase8StorefrontTestCase;

class OriginalSyncIsolationTest extends Phase8StorefrontTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach ($this->stores as $key => $store) {
            $this->anchors[$key]->exec('CREATE TABLE users (id INTEGER PRIMARY KEY)');
            $this->anchors[$key]->exec('CREATE TABLE boxes (id INTEGER PRIMARY KEY, name TEXT, currency TEXT)');
            $this->anchors[$key]->exec('CREATE TABLE expenses (id INTEGER PRIMARY KEY, name TEXT, price REAL, expense_type TEXT, expense_date TEXT, box_id INTEGER, payment_method TEXT, notes TEXT, created_at TEXT, updated_at TEXT)');
            $this->anchors[$key]->exec("INSERT INTO boxes VALUES(1,'Synthetic box','ILS')");
            $amount = $key === 'a' ? 30 : 90;
            $this->anchors[$key]->exec("INSERT INTO expenses VALUES(1,'Synthetic expense',{$amount},'general','2026-11-28',1,'cash','',NULL,NULL)");
            $this->anchors[$key]->exec('CREATE TABLE employee_task_templates (id INTEGER PRIMARY KEY, updated_at TEXT)');
            $this->anchors[$key]->exec('CREATE TABLE employee_tasks (id INTEGER PRIMARY KEY, parent_id INTEGER, template_id INTEGER, updated_at TEXT)');
            $this->anchors[$key]->exec('CREATE TABLE employee_task_occurrences (id INTEGER PRIMARY KEY, legacy_task_id INTEGER, template_id INTEGER, updated_at TEXT)');
            $this->anchors[$key]->exec('INSERT INTO employee_task_templates (id) VALUES(1)');
            $this->anchors[$key]->exec('INSERT INTO employee_tasks (id,template_id) VALUES(1,1)');
            $this->anchors[$key]->exec('INSERT INTO employee_task_occurrences (id,legacy_task_id,template_id) VALUES(1,1,1)');
            app(TenantExecution::class)->run($store, function () {
                (require database_path('migrations/2026_11_20_100000_create_inventory_web_portal.php'))->up();
                (require database_path('migrations/2026_11_28_000001_add_is_paused_to_employee_tasks.php'))->up();
                DB::table('inventory_location_balances')->insert(['identity_key' => 'product:1:variant:main', 'product_id' => 1, 'showroom' => 10, 'warehouse' => 20, 'version' => 1]);
            });
        }
    }

    public function test_imported_services_keep_matching_local_ids_in_the_selected_tenant(): void
    {
        app(TenantExecution::class)->run($this->stores['a'], function () {
            app(EmployeeTaskPauseService::class)->setPaused(1, null, true);
            app(InventoryLocationService::class)->mirrorMovement(1, null, -2, 30, 28, 'sale');
        });
        foreach (['b', 'a', 'b'] as $key) {
            app(TenantExecution::class)->run($this->stores[$key], function () use ($key) {
                $this->assertSame($key === 'a', (bool) DB::table('employee_tasks')->where('id', 1)->value('is_paused'));
                $this->assertSame($key === 'a', (bool) DB::table('employee_task_occurrences')->where('id', 1)->value('is_paused'));
                $this->assertSame($key === 'a' ? 8 : 10, (int) DB::table('inventory_location_balances')->value('showroom'));
                $report = app(FinancialAccountingReportService::class)->report('expenses-summary', [
                    'from_date' => '2026-11-01', 'to_date' => '2026-11-30', 'currency' => 'شيكل',
                ]);
                $this->assertSame($key === 'a' ? 30.0 : 90.0, $report['summary']['period_total']);
            });
        }
    }

    public function test_unreviewed_employee_and_inventory_entry_points_stay_closed(): void
    {
        foreach (['/inventory', '/inventory/login', '/inventory/products'] as $path) {
            $this->getJson($path)->assertStatus(503);
        }
        $this->getJson('/api/admin/accounting-reports/expenses-summary')->assertUnauthorized();
        $this->getJson('/api/employee/paused/tasks')->assertUnauthorized();
        $this->postJson('/api/employee/task/pause', ['task_id' => 1, 'is_paused' => true])->assertUnauthorized();
        $this->artisan('inventory-web:user', ['email' => 'synthetic@example.test'])->assertFailed();
    }
}
