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

class PurchasesWorkspaceTest extends Phase8StorefrontTestCase
{
    private string $mediaRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mediaRoot = 'F:/retail-platform-build-cache/purchase-media-tests/'.Str::uuid();
        config()->set('tenant_operations.files_root', $this->mediaRoot.'/files');
        config()->set('tenant_operations.backup_root', $this->mediaRoot.'/backups');
        foreach ($this->stores as $key => $store) {
            EmployeeWorkspaceSchema::create($this->anchors[$key]);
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
                if (! preg_match('~^F:/retail-platform-build-cache/purchase-media-tests/[a-f0-9-]{36}$~D', $resolved) || is_link($this->mediaRoot)) {
                    throw new \LogicException('Unsafe purchase fixture cleanup.');
                }
                File::deleteDirectory($resolved);
            }
        } finally {
            parent::tearDown();
        }
    }

    private function operation(string $path, array $body = [], ?string $key = null, string $method = 'POST', string $store = 'a')
    {
        $this->flushHeaders();

        return $this->json($method, '/api/'.$path, $body, ['Authorization' => 'Bearer '.$this->tokens[$store],
            'X-Store-ID' => $this->stores[$store]->id, 'X-Operation-ID' => $key ?? (string) Str::uuid()]);
    }

    private function createPurchase(): int
    {
        $key = (string) Str::uuid();
        $body = ['seller_id' => 1, 'currency' => 'شيكل', 'products' => [['product_id' => 1, 'quantity' => 3, 'purchase_price' => 20]]];
        $response = $this->operation('add/bill', $body, $key)->assertJsonPath('status', 'success');
        $this->operation('add/bill', $body, $key)->assertJsonPath('bill_id', $response->json('bill_id'));

        return (int) $response->json('bill_id');
    }

    public function test_purchase_receiving_payment_and_return_are_replay_safe_and_tenant_local(): void
    {
        $initial = (int) $this->anchors['a']->query('SELECT stock FROM products WHERE id=1')->fetchColumn();
        $bill = $this->createPurchase();
        $this->assertSame($initial, (int) $this->anchors['a']->query('SELECT stock FROM products WHERE id=1')->fetchColumn());
        $item = (int) $this->anchors['a']->query('SELECT id FROM bill_items LIMIT 1')->fetchColumn();
        $receive = ['bill_id' => $bill, 'items' => [['bill_item_id' => $item, 'accepted_quantity' => 3, 'unit_price' => 20]]];
        $key = (string) Str::uuid();
        $this->operation('purchase/receive', $receive, $key)->assertJsonPath('status', 'success');
        $this->operation('purchase/receive', $receive, $key)->assertJsonPath('status', 'success');
        $this->assertSame($initial + 3, (int) $this->anchors['a']->query('SELECT stock FROM products WHERE id=1')->fetchColumn());
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM purchase_receipts')->fetchColumn());
        $this->operation('purchase/finalize', ['bill_id' => $bill])->assertJsonPath('status', 'success');
        $key = (string) Str::uuid();
        $payment = ['bill_id' => $bill, 'amount' => 60, 'box_id' => 1];
        $this->operation('purchase/payment', $payment, $key)->assertJsonPath('status', 'success');
        $this->operation('purchase/payment', $payment, $key)->assertJsonPath('status', 'success');
        $this->assertSame(940.0, (float) $this->anchors['a']->query('SELECT total FROM boxes WHERE id=1')->fetchColumn());
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM purchase_payments')->fetchColumn());
        $this->operation('purchase/payment', [...$payment, 'amount' => 61], $key)->assertStatus(409);
        $return = $this->operation('purchase/returns', ['bill_id' => $bill, 'items' => [['bill_item_id' => $item, 'quantity' => 1]]])
            ->assertCreated()->assertJsonPath('status', 'success')->json('purchase_return.id');
        $key = (string) Str::uuid();
        $this->operation('purchase/returns/'.$return.'/confirm', [], $key)->assertJsonPath('status', 'success');
        $this->operation('purchase/returns/'.$return.'/confirm', [], $key)->assertJsonPath('status', 'success');
        $this->assertSame($initial + 2, (int) $this->anchors['a']->query('SELECT stock FROM products WHERE id=1')->fetchColumn());
        $this->operation('purchase/returns/'.$return.'/deliver')->assertJsonPath('status', 'success');
        $key = (string) Str::uuid();
        $settle = ['type' => 'cash_refund', 'amount' => 20, 'box_id' => 1];
        $this->operation('purchase/returns/'.$return.'/settle', $settle, $key)->assertJsonPath('status', 'success');
        $this->operation('purchase/returns/'.$return.'/settle', $settle, $key)->assertJsonPath('status', 'success');
        $this->assertSame(960.0, (float) $this->anchors['a']->query('SELECT total FROM boxes WHERE id=1')->fetchColumn());
        $this->assertSame(0, (int) $this->anchors['b']->query('SELECT COUNT(*) FROM bills')->fetchColumn());
        $this->assertSame(1000.0, (float) $this->anchors['b']->query('SELECT total FROM boxes WHERE id=1')->fetchColumn());
        $this->operation('get/bill/details', ['bill_id' => $bill], '', 'POST', 'b')->assertJsonPath('status', 'error');
        $key = (string) Str::uuid();
        $purge = ['bill_id' => $bill, 'reason' => 'Synthetic purchase reversal'];
        $this->operation('purchase/purge', $purge, $key)->assertJsonPath('status', 'success');
        $this->operation('purchase/purge', $purge, $key)->assertJsonPath('status', 'success');
        $this->assertSame(1000.0, (float) $this->anchors['a']->query('SELECT total FROM boxes WHERE id=1')->fetchColumn());
        $this->assertSame($initial, (int) $this->anchors['a']->query('SELECT stock FROM products WHERE id=1')->fetchColumn());
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM purchase_invoice_purge_backups')->fetchColumn());
    }

    public function test_purchase_evidence_is_private_and_deduplicated_by_operation(): void
    {
        $bill = $this->createPurchase();
        $image = UploadedFile::fake()->image('evidence.png', 3, 3);
        $bytes = file_get_contents($image->getPathname());
        $key = (string) Str::uuid();
        $upload = function () use ($bill, $bytes, $key) {
            $this->flushHeaders();

            return $this->call('POST', '/api/purchase/attachments', ['bill_id' => $bill], [],
                ['files' => [UploadedFile::fake()->createWithContent('evidence.png', $bytes)]],
                ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens['a'],
                    'HTTP_X_STORE_ID' => $this->stores['a']->id, 'HTTP_X_OPERATION_ID' => $key]);
        };
        $first = $upload()->assertJsonPath('status', 'success');
        $upload()->assertJsonPath('attachments.0.id', $first->json('attachments.0.id'));
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM purchase_attachments')->fetchColumn());
        $this->assertCount(1, File::allFiles($this->mediaRoot.'/files'));
        $url = $first->json('attachments.0.url');
        $this->assertStringContainsString('/PurchaseEvidence/', $url);
        $this->flushHeaders();
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->flushHeaders();
        $this->get($url, ['X-Store-ID' => $this->stores['b']->id])->assertForbidden();
    }

    public function test_employee_without_purchasing_permission_cannot_read_or_write(): void
    {
        app(TenantExecution::class)->run($this->stores['a'], function () {
            User::forceCreate(['id' => 2, 'name' => 'Synthetic employee', 'email' => 'employee@example.test', 'type' => 'employee', 'password' => 'unused']);
            DB::table('employee_details')->insert(['id' => 1, 'user_id' => 2, 'is_suspended' => false]);
        });
        $this->memberships['a']->update(['role' => 'employee', 'tenant_user_id' => 2]);
        $this->tokens['a'] = app(StoreTokenIssuer::class)->issue($this->owner, $this->memberships['a']);
        $this->operation('unfinished/bills', [], '', 'GET')->assertForbidden();
        $this->operation('add/bill')->assertForbidden();
        $this->assertSame(0, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM bills')->fetchColumn());
    }
}
