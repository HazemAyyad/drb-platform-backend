<?php

namespace Tests\Feature\Phase9;

use App\Models\User;
use App\Tenancy\Operations\TenantExecution;
use App\Tenancy\StoreTokenIssuer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\EmployeeWorkspaceSchema;
use Tests\Support\Phase8StorefrontTestCase;

class ChecksWorkspaceTest extends Phase8StorefrontTestCase
{
    private string $mediaRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mediaRoot = 'F:/retail-platform-build-cache/check-media-tests/'.Str::uuid();
        config()->set('tenant_operations.files_root', $this->mediaRoot.'/files');
        config()->set('tenant_operations.backup_root', $this->mediaRoot.'/backups');
        foreach ($this->stores as $key => $store) {
            EmployeeWorkspaceSchema::create($this->anchors[$key]);
            // Reproduce defaults from the three check migrations; metadata has
            // column types only. Both databases remain anchored SQLite RAM.
            foreach (['incoming_checks', 'outgoing_checks'] as $table) {
                $this->anchors[$key]->exec("CREATE TRIGGER {$table}_status_default AFTER INSERT ON {$table} WHEN NEW.status IS NULL BEGIN UPDATE {$table} SET status='not_cashed' WHERE id=NEW.id; END");
            }
            app(TenantExecution::class)->run($store, function () {
                (require database_path('migrations/2026_11_29_000002_create_employee_operation_requests_table.php'))->up();
                User::forceCreate(['id' => 1, 'name' => 'Synthetic owner', 'email' => 'owner@example.test', 'type' => 'admin', 'password' => 'unused']);
                DB::table('sellers')->insert(['id' => 1, 'name' => 'Synthetic supplier', 'phone' => '00000000']);
                DB::table('boxes')->insert(['id' => 1, 'name' => 'Synthetic till', 'currency' => 'شيكل', 'total' => 1000, 'is_shown' => true]);
            });
        }
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->mediaRoot) && is_dir($this->mediaRoot)) {
                $resolved = str_replace('\\', '/', realpath($this->mediaRoot));
                if (! preg_match('~^F:/retail-platform-build-cache/check-media-tests/[a-f0-9-]{36}$~D', $resolved) || is_link($this->mediaRoot)) {
                    throw new \LogicException('Unsafe check fixture cleanup.');
                }
                File::deleteDirectory($resolved);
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

    public function test_incoming_cash_and_outgoing_payment_never_repeat_or_cross_stores(): void
    {
        Http::fake();
        config()->set('services.twilio.account_sid', 'synthetic-global-account');
        config()->set('services.twilio.auth_token', 'synthetic-global-token');
        config()->set('services.twilio.from', '+15550000000');
        app(TenantExecution::class)->run($this->stores['a'], function () {
            DB::table('check_notification_rules')->insert(['id' => 1, 'type' => 'cashed', 'check_direction' => 'incoming',
                'channel' => 'sms', 'recipient' => 'owner', 'trigger_mode' => 'on_action', 'message' => 'Synthetic check', 'is_active' => true]);
        });
        $common = ['total' => 100, 'due_date' => '2027-01-01', 'currency' => 'شيكل', 'bank_name' => 'Synthetic bank'];
        $key = (string) Str::uuid();
        $body = [...$common, 'from_seller' => 1, 'check_id' => 'synthetic-in'];
        $this->operation('add/incoming/check', $body, $key)->assertJsonPath('status', 'success');
        $this->operation('add/incoming/check', $body, $key)->assertJsonPath('status', 'success');
        $id = (int) $this->anchors['a']->query('SELECT id FROM incoming_checks LIMIT 1')->fetchColumn();
        $key = (string) Str::uuid();
        $this->operation('cash/incoming/check/to/box', ['incoming_check_id' => $id, 'box_id' => 1], $key)->assertJsonPath('status', 'success');
        $this->operation('cash/incoming/check/to/box', ['incoming_check_id' => $id, 'box_id' => 1], $key)->assertJsonPath('status', 'success');
        $this->assertSame(1100.0, (float) $this->anchors['a']->query('SELECT total FROM boxes WHERE id=1')->fetchColumn());
        $this->operation('cash/incoming/check/to/box', ['incoming_check_id' => $id, 'box_id' => 1])->assertJsonPath('status', 'error');
        $this->operation('add/outgoing/check', [...$common, 'seller_id' => 1, 'total' => 60, 'check_id' => 'synthetic-out'])->assertJsonPath('status', 'success');
        $id = (int) $this->anchors['a']->query('SELECT id FROM outgoing_checks LIMIT 1')->fetchColumn();
        $key = (string) Str::uuid();
        $this->operation('cash/outgoing/check/from/box', ['outgoing_check_id' => $id, 'box_id' => 1], $key)->assertJsonPath('status', 'success');
        $this->operation('cash/outgoing/check/from/box', ['outgoing_check_id' => $id, 'box_id' => 1], $key)->assertJsonPath('status', 'success');
        $this->assertSame(1040.0, (float) $this->anchors['a']->query('SELECT total FROM boxes WHERE id=1')->fetchColumn());
        $this->assertSame('skipped', $this->anchors['a']->query('SELECT status FROM check_notification_logs LIMIT 1')->fetchColumn());
        $this->assertSame(0, (int) $this->anchors['b']->query('SELECT COUNT(*) FROM incoming_checks')->fetchColumn());
        $this->assertSame(0, (int) $this->anchors['b']->query('SELECT COUNT(*) FROM outgoing_checks')->fetchColumn());
        Http::assertNothingSent();
    }

    public function test_check_picture_is_private_and_shared_show_is_a_read(): void
    {
        $this->flushHeaders();
        $this->call('POST', '/api/add/incoming/check', ['from_seller' => 1, 'total' => 100, 'due_date' => '2027-01-01',
            'currency' => 'شيكل', 'bank_name' => 'Synthetic bank', 'check_id' => 'synthetic-image'], [],
            ['front_image' => UploadedFile::fake()->image('front.png', 4, 4)], ['HTTP_ACCEPT' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens['a'], 'HTTP_X_OPERATION_ID' => (string) Str::uuid()])
            ->assertJsonPath('status', 'success');
        $id = (int) $this->anchors['a']->query('SELECT id FROM incoming_checks LIMIT 1')->fetchColumn();
        $url = $this->operation('show/check', ['incoming_check_id' => $id], '')->assertJsonPath('status', 'success')->json('check.front_image');
        $this->assertStringContainsString('/IncomingCheckImages/front/', $url);
        $this->flushHeaders();
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->flushHeaders();
        $this->get($url, ['X-Store-ID' => $this->stores['b']->id])->assertForbidden();
        $this->assertCount(1, File::allFiles($this->mediaRoot.'/files'));
    }

    public function test_employee_check_permissions_and_visible_cashbox_are_required(): void
    {
        app(TenantExecution::class)->run($this->stores['a'], function () {
            User::forceCreate(['id' => 2, 'name' => 'Synthetic employee', 'email' => 'employee@example.test', 'type' => 'employee', 'password' => 'unused']);
            DB::table('employee_details')->insert(['id' => 1, 'user_id' => 2, 'is_suspended' => false]);
            DB::table('permissions')->insert(['id' => 91, 'name_en' => 'Checks Incoming View']);
        });
        $this->memberships['a']->update(['role' => 'employee', 'tenant_user_id' => 2]);
        $this->tokens['a'] = app(StoreTokenIssuer::class)->issue($this->owner, $this->memberships['a']);
        $this->operation('not-cashed/incoming/checks', [], '', 'GET')->assertForbidden();
        $this->anchors['a']->exec('INSERT INTO employee_permissions(employee_id,permission_id) VALUES(1,91)');
        $this->operation('not-cashed/incoming/checks', [], '', 'GET')->assertJsonPath('status', 'success');
        $this->operation('cash/incoming/check/to/box', ['incoming_check_id' => 1, 'box_id' => 1])->assertForbidden();
        $this->operation('not-cashed/outgoing/checks', [], '', 'GET')->assertForbidden();
        $this->operation('show/check', ['outgoing_check_id' => 1], '')->assertForbidden();
    }

    public function test_archived_check_filters_and_summary_routes_have_real_controller_handlers(): void
    {
        foreach (['cancelled/incoming/checks', 'returned/incoming/checks', 'cashed/incoming/checks',
            'cashed/to/box/incoming/checks', 'cancelled/outgoing/checks', 'returned/outgoing/checks',
            'cashed/outgoing/checks', 'general/outgoing/checks/data'] as $path) {
            $this->operation($path, [], '', 'GET')->assertOk()->assertJsonPath('status', 'success');
        }
    }
}
