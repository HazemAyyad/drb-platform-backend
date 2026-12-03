<?php

namespace Tests\Feature\Phase9;

use App\Models\User;
use App\Tenancy\Operations\TenantExecution;
use App\Tenancy\StoreTokenIssuer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\EmployeeWorkspaceSchema;
use Tests\Support\Phase8StorefrontTestCase;

class GeneralDataWorkspaceTest extends Phase8StorefrontTestCase
{
    private string $mediaRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mediaRoot = 'F:/retail-platform-build-cache/general-data-media-tests/'.Str::uuid();
        config()->set('tenant_operations.files_root', $this->mediaRoot);
        foreach ($this->stores as $key => $store) {
            EmployeeWorkspaceSchema::create($this->anchors[$key]);
            app(TenantExecution::class)->run($store, function () {
                (require database_path('migrations/2026_11_29_000002_create_employee_operation_requests_table.php'))->up();
                User::forceCreate(['id' => 1, 'name' => 'Synthetic owner', 'email' => 'owner@example.test', 'type' => 'admin', 'password' => 'unused']);
                DB::table('customers')->insert(['id' => 1, 'name' => 'Synthetic customer']);
                DB::table('boxes')->insert(['id' => 1, 'name' => 'Synthetic till', 'currency' => 'شيكل', 'total' => 1000, 'is_shown' => true]);
            });
        }
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->mediaRoot) && is_dir($this->mediaRoot)) {
                $path = str_replace('\\', '/', realpath($this->mediaRoot));
                if (! preg_match('~^F:/retail-platform-build-cache/general-data-media-tests/[a-f0-9-]{36}$~D', $path) || is_link($this->mediaRoot)) {
                    throw new \LogicException('Unsafe contact fixture cleanup.');
                }
                File::deleteDirectory($path);
            }
        } finally {
            parent::tearDown();
        }
    }

    private function operation(string $path, array $body = [], ?string $key = null, string $method = 'POST')
    {
        $this->flushHeaders();

        return $this->json($method, '/api/'.$path, $body, ['Authorization' => 'Bearer '.$this->tokens['a'],
            'X-Store-ID' => $this->stores['a']->id, 'X-Operation-ID' => $key ?? (string) Str::uuid()]);
    }

    public function test_person_id_and_category_images_stay_in_the_selected_store(): void
    {
        $this->flushHeaders();
        $created = $this->call('POST', '/api/create/person', ['person_type' => 'customer', 'type' => 'retail', 'name' => 'Synthetic private contact'], [],
            ['ID_image' => [UploadedFile::fake()->image('id.png', 4, 4)]],
            ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens['a'], 'HTTP_X_STORE_ID' => $this->stores['a']->id, 'HTTP_X_OPERATION_ID' => (string) Str::uuid()])->assertJsonPath('status', 'success');
        $id = $created->json('customer_id');
        $shown = $this->operation('show/person', ['customer_id' => $id], '')->assertJsonPath('status', 'success');
        $url = $shown->json('person_details.ID_image.0');
        $this->assertStringContainsString('/platform-media/'.$this->stores['a']->id.'/', $url);
        $this->flushHeaders();
        $this->get($url, ['Accept' => 'application/json'])->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->flushHeaders();
        $this->get(str_replace($this->stores['a']->id, $this->stores['b']->id, $url), ['Accept' => 'application/json'])->assertNotFound();
        $this->flushHeaders();
        $category = $this->call('POST', '/api/admin/category/store', ['nameAr' => 'Synthetic image category'], [],
            ['image' => UploadedFile::fake()->image('category.png', 4, 4)],
            ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens['a'], 'HTTP_X_STORE_ID' => $this->stores['a']->id, 'HTTP_X_OPERATION_ID' => (string) Str::uuid()])->assertJsonPath('status', 'success');
        $this->assertStringContainsString('/platform-media/'.$this->stores['a']->id.'/', $category->json('category.imageUrl'));
        $this->operation('edit/person', ['customer_id' => $id, 'type' => 'retail', 'name' => 'Keep private ID', 'ID_image' => [$url]])->assertJsonPath('status', 'success');
        $this->assertCount(1, json_decode($this->anchors['a']->query('SELECT ID_image FROM customers WHERE id='.$id)->fetchColumn(), true));
    }

    public function test_contact_changes_and_person_product_preferences_are_private_and_replay_safe(): void
    {
        $key = (string) Str::uuid();
        $person = ['person_type' => 'customer', 'type' => 'retail', 'name' => 'Synthetic contact', 'phone' => '+970 599123456'];
        $created = $this->operation('create/person', $person, $key)->assertJsonPath('status', 'success');
        $this->operation('create/person', $person, $key)->assertJsonPath('customer_id', $created->json('customer_id'));
        $id = $created->json('customer_id');
        $this->operation('edit/person', ['customer_id' => $id, 'type' => 'retail', 'name' => 'Synthetic changed'])->assertJsonPath('status', 'success');
        $this->operation('show/person', ['customer_id' => $id], '')->assertJsonPath('status', 'success');
        $key = (string) Str::uuid();
        $preference = ['customer_id' => $id, 'product_id' => 1, 'custom_price' => 25, 'price_tiers' => [['min_qty' => 10, 'unit_price' => 20]]];
        $this->operation('person-product-settings', $preference, $key)->assertJsonPath('status', 'success');
        $this->operation('person-product-settings', $preference, $key)->assertJsonPath('status', 'success');
        $this->operation('person-product-settings', ['customer_id' => $id], '', 'GET')->assertJsonCount(1, 'settings')->assertJsonPath('settings.0.custom_price', 25);
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM person_product_settings')->fetchColumn());
        $this->assertSame(0, (int) $this->anchors['b']->query('SELECT COUNT(*) FROM person_product_settings')->fetchColumn());
        $this->assertSame(1, (int) $this->anchors['b']->query('SELECT COUNT(*) FROM customers')->fetchColumn());
        $this->assertSame(1000.0, (float) $this->anchors['a']->query('SELECT total FROM boxes WHERE id=1')->fetchColumn());
    }

    public function test_category_mutations_retain_ids_and_do_not_open_unauthorized_contacts(): void
    {
        $key = (string) Str::uuid();
        $category = $this->operation('admin/category/store', ['nameAr' => 'Synthetic category'], $key)->assertJsonPath('status', 'success')->json('category.id');
        $this->operation('admin/category/store', ['nameAr' => 'Synthetic category'], $key)->assertJsonPath('category.id', $category);
        $this->operation('admin/category/update', ['category_id' => $category, 'nameAr' => 'Synthetic renamed'])->assertJsonPath('status', 'success');
        $this->operation('admin/subcategory/store', ['mainCategoryId' => $category, 'nameAr' => 'Synthetic subcategory'])->assertJsonPath('status', 'success');
        $this->operation('admin/subcategories/by-category', ['category_id' => $category], '')->assertJsonPath('status', 'success');
        app(TenantExecution::class)->run($this->stores['a'], function () {
            User::forceCreate(['id' => 2, 'name' => 'Synthetic employee', 'email' => 'employee@example.test', 'type' => 'employee', 'password' => 'unused']);
            DB::table('employee_details')->insert(['id' => 1, 'user_id' => 2, 'is_suspended' => false]);
        });
        $this->memberships['a']->update(['role' => 'employee', 'tenant_user_id' => 2]);
        $this->tokens['a'] = app(StoreTokenIssuer::class)->issue($this->owner, $this->memberships['a']);
        $this->operation('create/person', ['person_type' => 'customer', 'name' => 'Forbidden'])->assertForbidden();
        $this->operation('admin/category/store', ['nameAr' => 'Forbidden'])->assertForbidden();
        $this->operation('all/customers',[],'','GET')->assertForbidden();
        $this->operation('employees/1/points/add', ['points' => 5, 'category' => 'Forbidden'])->assertForbidden();
        $this->flushHeaders();
        $this->postJson('/api/create/person',['person_type' => 'customer', 'name' => 'Old token'],['Authorization' => 'Bearer 1|synthetic-legacy'])->assertUnauthorized();
    }

    public function test_bank_directory_writes_replay_once_and_stay_in_the_selected_store(): void
    {
        $key = (string) Str::uuid();
        $created = $this->operation('banks', ['name' => 'Synthetic bank'], $key)
            ->assertOk()->assertJsonPath('status', 'success');
        $id = $created->json('bank.id');
        $this->operation('banks', ['name' => 'Synthetic bank'], $key)->assertJsonPath('bank.id', $id);
        $this->operation('banks/'.$id, ['name' => 'Synthetic renamed bank'], null, 'PUT')->assertJsonPath('status', 'success');
        $this->operation('banks/find-or-create', ['name' => 'Synthetic renamed bank'])->assertJsonPath('bank.id', $id);
        $this->operation('banks', [], '', 'GET')->assertJsonCount(1, 'banks');
        $this->assertSame(0, (int) $this->anchors['b']->query('SELECT COUNT(*) FROM banks')->fetchColumn());
        $this->operation('banks/'.$id, [], null, 'DELETE')->assertJsonPath('status', 'success');
        $this->assertSame(0, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM banks')->fetchColumn());
    }

    public function test_special_tasks_keep_private_media_and_replay_without_creating_duplicates(): void
    {
        $key = (string) Str::uuid();
        $body = ['name' => 'Synthetic special task', 'start_date' => '2026-12-03 09:00:00',
            'end_date' => '2026-12-03 10:00:00', 'task_recurrence' => 'noRepeat'];
        $this->operation('create/special/task', $body, $key)->assertJsonPath('status', 'success');
        $this->operation('create/special/task', $body, $key)->assertJsonPath('status', 'success');
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM special_tasks')->fetchColumn());
        $this->assertSame(0, (int) $this->anchors['b']->query('SELECT COUNT(*) FROM special_tasks')->fetchColumn());
        $id = (int) $this->anchors['a']->query('SELECT id FROM special_tasks')->fetchColumn();
        $this->operation('cancel/special/task', ['special_task_id' => $id])->assertJsonPath('status', 'success');
        $this->operation('restore/special/task', ['special_task_id' => $id])->assertJsonPath('status', 'success');
        $this->assertSame(0, (int) $this->anchors['a']->query('SELECT is_canceled FROM special_tasks')->fetchColumn());
        $this->flushHeaders();
        $this->call('POST', '/api/create/special/task', $body + ['name' => 'Synthetic media task'], [],
            ['admin_img' => [UploadedFile::fake()->image('proof.png', 4, 4)]],
            ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens['a'], 'HTTP_X_STORE_ID' => $this->stores['a']->id, 'HTTP_X_OPERATION_ID' => (string) Str::uuid()])->assertJsonPath('status', 'success');
        $id = (int) $this->anchors['a']->query('SELECT MAX(id) FROM special_tasks')->fetchColumn();
        $shown = $this->operation('show/special/task', ['special_task_id' => $id], '')->assertJsonPath('status', 'success');
        $url = $shown->json('special_task.admin_img.0');
        $this->assertStringContainsString('/platform-media/'.$this->stores['a']->id.'/', $url);
        $this->flushHeaders();
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->flushHeaders();
        $this->get(str_replace($this->stores['a']->id, $this->stores['b']->id, $url))->assertNotFound();
    }

    public function test_sales_preferences_do_not_change_another_shop_or_carrier_credentials(): void
    {
        $this->operation('sales/settings', [], '', 'GET')->assertOk()->assertJsonPath('status', 'success');
        $key = (string) Str::uuid();
        $this->operation('sales/settings', ['sales_daily_variance_alert_threshold' => 45], $key, 'PUT')->assertJsonPath('status', 'success');
        $this->operation('sales/settings', ['sales_daily_variance_alert_threshold' => 45], $key, 'PUT')->assertJsonPath('status', 'success');
        $this->operation('sales/settings', [], '', 'GET')->assertJsonPath('settings.sales_daily_variance_alert_threshold', 45);
        $this->operation('sales/settings', ['sales_daily_variance_alert_threshold' => 99, 'shiply' => ['api_key' => 'forbidden']], null, 'PUT')->assertUnprocessable();
        $this->operation('sales/settings', [], '', 'GET')->assertJsonPath('settings.sales_daily_variance_alert_threshold', 45);
        $this->assertSame(0, (int) $this->anchors['b']->query('SELECT COUNT(*) FROM app_settings')->fetchColumn());
    }

    public function test_employee_points_evidence_and_mutations_do_not_cross_shops_or_repeat(): void
    {
        foreach ($this->stores as $store) {
            app(TenantExecution::class)->run($store, function () {
                User::forceCreate(['id' => 2, 'name' => 'Synthetic staff', 'email' => 'staff@example.test', 'type' => 'employee', 'password' => 'unused']);
                DB::table('employee_details')->insert(['id' => 1, 'user_id' => 2, 'is_suspended' => false]);
            });
        }
        $key = (string) Str::uuid();
        $body = ['points' => 5, 'category' => 'Synthetic award', 'points_date' => '2026-12-03'];
        $this->operation('employees/1/points/add', $body, $key)->assertJsonPath('status', 'success');
        $this->operation('employees/1/points/add', $body, $key)->assertJsonPath('status', 'success');
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM employee_points_logs')->fetchColumn());
        $this->assertSame(0, (int) $this->anchors['b']->query('SELECT COUNT(*) FROM employee_points_logs')->fetchColumn());
        $this->flushHeaders();
        $created = $this->call('POST', '/api/employees/1/points/deduct', $body, [],
            ['image' => UploadedFile::fake()->image('proof.png', 4, 4)],
            ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens['a'], 'HTTP_X_STORE_ID' => $this->stores['a']->id, 'HTTP_X_OPERATION_ID' => (string) Str::uuid()])->assertJsonPath('status', 'success');
        $url = $created->json('log.image_url');
        $this->assertStringContainsString('/EmployeePointsEvidence/', $url);
        $this->flushHeaders();
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->flushHeaders();
        $this->get(str_replace($this->stores['a']->id, $this->stores['b']->id, $url))->assertNotFound();
    }

    public function test_deposit_registration_keeps_receipts_private_and_cannot_repeat(): void
    {
        $key = (string) Str::uuid();
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->flushHeaders();
            $this->call('POST', '/api/add/deposit', ['deposit_way' => 'cash', 'customer_id' => 1, 'box_id' => 1, 'total' => 25], [],
                ['receipt_image' => UploadedFile::fake()->image('receipt.png', 4, 4)],
                ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens['a'], 'HTTP_X_STORE_ID' => $this->stores['a']->id, 'HTTP_X_OPERATION_ID' => $key])->assertJsonPath('status', 'success');
        }
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM deposits')->fetchColumn());
        $this->assertSame(0, (int) $this->anchors['b']->query('SELECT COUNT(*) FROM deposits')->fetchColumn());
        $name = $this->anchors['a']->query('SELECT receipt_image FROM deposits')->fetchColumn();
        $this->assertMatchesRegularExpression('/^[a-f0-9-]{36}\.png$/D', $name);
        $this->assertFileExists($this->mediaRoot.'/tenants/'.$this->stores['a']->id.'/employee-media/DepositReceipts/'.$name);
        // Preserve the original registration endpoint: it records a receipt and does not credit a cash box.
        $this->assertSame(1000.0, (float) $this->anchors['a']->query('SELECT total FROM boxes WHERE id=1')->fetchColumn());
    }

    public function test_smart_home_reuses_only_explicit_owner_login_and_keeps_other_shops_distinct(): void
    {
        foreach ($this->stores as $key => $store) {
            $settings = ['access_id' => 'synthetic-project', 'access_secret' => 'synthetic-secret', 'region' => 'central_europe'];
            if ($key === 'a') {
                $settings['uid_logins'] = ['1' => ['uid' => 'doctorbike_user_1', 'password' => str_repeat('a', 64)]];
            }
            app(\App\Tenancy\Runtime\IntegrationConnections::class)->save($store->id, 'tuya', $settings, true);
        }
        $login = $this->operation('smart-home/tuya-user', [], '', 'GET')->assertOk()->assertJsonPath('tuya_user.uid_login.uid', 'doctorbike_user_1');
        $this->assertSame(str_repeat('a', 64), $login->json('tuya_user.uid_login.password'));
        $body = ['name' => 'Synthetic home'];
        $key = (string) Str::uuid();
        $home = $this->operation('smart-home/homes', $body, $key)->assertCreated()->json('home.id');
        $this->operation('smart-home/homes', $body, $key)->assertCreated()->assertJsonPath('home.id', $home);
        $this->operation('smart-home/homes', [], '', 'GET')->assertJsonCount(1, 'homes');
        $this->assertSame(0, (int) $this->anchors['b']->query('SELECT COUNT(*) FROM smart_homes')->fetchColumn());
        $this->flushHeaders();
        $other = $this->getJson('/api/smart-home/tuya-user', ['Authorization' => 'Bearer '.$this->tokens['b'], 'X-Store-ID' => $this->stores['b']->id])->assertOk();
        $this->assertStringStartsWith('rp_', $other->json('tuya_user.uid_login.uid'));
        $this->assertNotSame($login->json('tuya_user.uid_login.password'), $other->json('tuya_user.uid_login.password'));
    }
}
