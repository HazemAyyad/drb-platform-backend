<?php

namespace Tests\Feature\Phase1;

use App\Models\AppSetting;
use App\Models\OnlineStore\OnlineStoreSettings;
use App\Models\User;
use App\Services\AdminNotificationService;
use Database\Seeders\TenantBaselineSeeder;
use Database\Seeders\TenantPermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class TenantBaselineTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->requireDisposableDatabase();
        if (getenv('RETAIL_DISPOSABLE_DB') !== config('database.connections.mysql.database')) {
            throw new \RuntimeException('Phase 1 tests require the exact audit schema.');
        }
        Http::preventStrayRequests();
        $this->instance(AdminNotificationService::class, $this->createStub(AdminNotificationService::class));
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->app && DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    public function test_baseline_is_empty_neutral_and_idempotent_without_overwriting_preferences(): void
    {
        foreach (['users', 'products', 'customers', 'sellers', 'sales_orders', 'instant_sales', 'whatsapp_accounts', 'accounting_journal_entries'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table.' contains business data');
        }
        $before = DB::table('permissions')->count();
        DB::table('permissions')->where('name_en', 'Online Store View')->update(['name' => 'Custom label', 'grant_policy' => 'admin_only']);
        AppSetting::set('employee_task_subtask_bonus_default', '17');
        $this->seed(TenantBaselineSeeder::class);
        $this->seed(TenantBaselineSeeder::class);
        $this->assertSame($before, DB::table('permissions')->count());
        $this->assertSame('admin_only', DB::table('permissions')->where('name_en', 'Online Store View')->value('grant_policy'));
        $this->assertSame('Custom label', DB::table('permissions')->where('name_en', 'Online Store View')->value('name'));
        $this->assertSame('17', AppSetting::query()->where('key', 'employee_task_subtask_bonus_default')->value('value'));
        $this->assertSame(1, DB::table('online_store_settings')->count());
        $this->assertFalse(OnlineStoreSettings::findOrFail(1)->store_enabled);
        $this->assertFalse(OnlineStoreSettings::findOrFail(1)->checkout_enabled);
        $this->assertNotSame([], TenantPermissionSeeder::PERMISSIONS);
        $this->assertFalse(DB::table('permissions')->whereIn('name_en', ['Hebron', 'Cash and boxes'])->exists());
        $this->assertFalse(DB::table('permissions')->where('name_en', 'like', '%,%')->exists());
        foreach (['Debts', 'Boxes Section', 'Special Tasks', 'Checks'] as $name) {
            $this->assertSame('admin_only', DB::table('permissions')->where('name_en', $name)->value('grant_policy'));
        }
        foreach (TenantPermissionSeeder::PERMISSIONS as $name) {
            $this->assertTrue(DB::table('permissions')->where('name_en', $name)->exists(), $name);
        }
        foreach (Route::getRoutes() as $route) {
            foreach ($route->gatherMiddleware() as $middleware) {
                if (is_string($middleware) && str_starts_with($middleware, 'check.permission:')) {
                    foreach (explode(',', substr($middleware, strlen('check.permission:'))) as $name) {
                        $this->assertTrue(DB::table('permissions')->where('name_en', $name)->exists(), $name);
                    }
                }
            }
        }
    }

    public function test_public_administrative_signup_and_diagnostic_surfaces_are_absent(): void
    {
        $users = User::count();
        foreach (['/api/register', '/api/quick/register', '/api/send/code', '/api/verify/code', '/register'] as $path) {
            $this->postJson($path, ['email' => 'unauthorized@example.test', 'password' => 'test-only'])->assertNotFound();
        }
        foreach (['/register', '/test/tasks', '/test/purge-sales-orders', '/test/run-storage-link', '/iclock/test', '/api/iclock/test', '/edit/1'] as $path) {
            $this->getJson($path)->assertNotFound();
        }
        $this->assertSame($users, User::count());
        foreach (Route::getRoutes() as $route) {
            $this->assertFalse(str_starts_with($route->uri(), 'test/'), $route->uri());
        }
        $this->assertFileDoesNotExist(public_path('deploy_once.php'));
        $this->assertFileDoesNotExist(public_path('purge_attendance_once.php'));
    }

    public function test_login_settings_and_empty_products_work_on_the_source_built_schema(): void
    {
        $user = new User;
        $user->forceFill(['name' => 'Disposable owner', 'email' => 'owner@example.test',
            'password' => Hash::make('disposable-test-password'), 'type' => 'admin', 'is_blocked' => false])->save();
        $login = $this->postJson('/api/login', ['email' => $user->email,
            'password' => 'disposable-test-password', 'fcm_token' => 'no_token']);
        $login->assertOk()->assertJsonPath('status', 'success');
        $this->assertNotEmpty($login->json('token'));
        $this->withToken($login->json('token'))->getJson('/api/app/settings')
            ->assertOk()->assertJsonPath('status', 'success');
        $this->withToken($login->json('token'))->getJson('/api/all/products')
            ->assertOk()->assertJsonPath('status', 'success')->assertJsonCount(0, 'products');
        $this->getJson('/OnlineStore/Catalog')->assertOk()->assertJsonCount(0, 'rows');
    }

    public function test_store_customer_registration_remains_available_without_creating_an_admin(): void
    {
        $this->postJson('/Users/Register', ['email' => 'customer@example.test',
            'type' => 'admin',
            'phoneNumber' => '0599000001', 'password' => 'disposable-test-password',
            'confirmPassword' => 'disposable-test-password'])->assertOk();
        $user = User::query()->where('email', 'customer@example.test')->firstOrFail();
        $this->assertSame('User', $user->type);
        $this->assertSame(0, User::query()->where('type', 'admin')->count());
        $this->assertSame(1, DB::table('online_store_account_links')->where('user_id', $user->id)->count());
    }

    public function test_platform_and_invalid_modes_fail_closed_before_database_access(): void
    {
        $connection = DB::connection();
        $originalMode = config('platform.mode');
        try {
            foreach (['platform', 'invalid', ''] as $mode) {
                config()->set('platform.mode', $mode);
                $connection->enableQueryLog();
                $connection->flushQueryLog();
                $this->postJson('/api/login', ['email' => 'owner@example.test', 'password' => 'test-only'])
                    ->assertStatus(503)->assertJsonPath('code', 'platform_runtime_unavailable');
                $this->assertSame([], $connection->getQueryLog());
                $connection->disableQueryLog();
            }
        } finally {
            config()->set('platform.mode', $originalMode);
        }
    }

    public function test_missing_operational_tokens_cannot_authorize_legacy_default_values(): void
    {
        config()->set('security_center.web_token', null);
        config()->set('platform.inventory_audit_token', null);
        $this->post('/security-center/login', ['token' => 'hazem'])->assertSessionHasErrors('token');
        $this->get('/inventory/legacy-audit?token=eshterelyDeploy2026SecureToken123')->assertForbidden();
    }
}
