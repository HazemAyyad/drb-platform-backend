<?php

namespace Tests\Feature\Phase9;

use App\Services\ShiplyService;
use App\Tenancy\Operations\OperationFailed;
use App\Tenancy\Operations\TenantExecution;
use App\Tenancy\Runtime\IntegrationConnections;
use App\Tenancy\Runtime\ShiplyStatusPoll;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\EmployeeWorkspaceSchema;
use Tests\Support\Phase9RuntimeTestCase;

class OwnedShiplyGatewayTest extends Phase9RuntimeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (! Schema::connection('platform')->hasTable('platform_provider_calls')) {
            (require database_path('platform-migrations/2026_12_02_000002_create_platform_provider_calls.php'))->up();
        }
        config()->set('platform_runtime.shiply_writes_enabled', true);
        foreach ($this->stores as $key => $store) {
            EmployeeWorkspaceSchema::create($this->anchors[$key]);
            app(IntegrationConnections::class)->save($store->id, 'shiply', ['api_key' => 'synthetic-shared-account', 'webhook_secret' => 'synthetic-webhook-secret', 'mode' => 'test'], true);
        }
    }

    private function request(string $operation): void
    {
        $request = Request::create('/api/sales/order/handover', 'POST');
        $request->headers->set('X-Operation-ID', $operation);
        $this->app->instance('request', $request);
    }

    private function parcelCall(string $shop, string $operation, string $method, string $path, array $payload = []): array
    {
        $this->request($operation);

        return app(TenantExecution::class)->run($this->stores[$shop], fn () => (new \ReflectionMethod(ShiplyService::class, 'request'))->invoke(app(ShiplyService::class), $method, $path, $payload, 'test'));
    }

    public function test_provider_creation_receipt_survives_tenant_rollback_and_shared_credentials_do_not_share_parcels(): void
    {
        Http::fake(fn ($request) => Http::response(str_contains($request->url(), '/parcels/create') ? ['parcel_code' => 'SYNTHETIC-OWN-A'] : ['success' => true, 'qr_code' => 'SYNTHETIC-QR'], 200));
        $operation = (string) Str::uuid();
        $this->request($operation);
        try {
            app(TenantExecution::class)->run($this->stores['a'], fn ($db) => $db->transaction(function () {
                (new \ReflectionMethod(ShiplyService::class, 'request'))->invoke(app(ShiplyService::class), 'POST', '/parcels/create', ['reference_number' => 'RP-SYNTHETIC-A'], 'test');
                throw new \RuntimeException('Synthetic tenant rollback after provider acknowledgement');
            }));
        } catch (\RuntimeException) {
        }
        $this->assertSame('SYNTHETIC-OWN-A', $this->parcelCall('a', $operation, 'POST', '/parcels/create', ['reference_number' => 'RP-SYNTHETIC-A'])['parcel_code']);
        Http::assertSentCount(1);
        $record = DB::connection('platform')->table('platform_provider_calls')->first();
        $this->assertSame('succeeded', $record->status);
        $this->assertStringNotContainsString('SYNTHETIC-OWN-A', $record->encrypted_result);
        $this->assertStringNotContainsString('RP-SYNTHETIC-A', $record->encrypted_request);
        $this->parcelCall('a', (string) Str::uuid(), 'GET', '/parcels/assignQRCode/SYNTHETIC-OWN-A');
        $this->parcelCall('a', (string) Str::uuid(), 'GET', '/parcels/cancel/SYNTHETIC-OWN-A');
        Http::assertSentCount(3);
        foreach (['GET /parcels/cancel/SYNTHETIC-OWN-A', 'GET /parcels/assignQRCode/SYNTHETIC-OWN-A', 'GET /parcels/SYNTHETIC-OWN-A'] as $target) {
            [$method,$path] = explode(' ', $target, 2);
            try {
                $this->parcelCall('b', (string) Str::uuid(), $method, $path);
                $this->fail();
            } catch (TenantAccessDenied $e) {
                $this->assertSame('shiply_parcel_not_owned', $e->getResponse()->getData(true)['code']);
            }
        }
        Http::assertSentCount(3);
        try {
            $this->parcelCall('a', $operation, 'POST', '/parcels/create', ['reference_number' => 'changed']);
            $this->fail();
        } catch (TenantAccessDenied $e) {
            $this->assertSame('shiply_operation_changed', $e->getResponse()->getData(true)['code']);
        }
    }

    public function test_status_poll_reads_only_its_local_deliveries_and_does_not_post_financial_delivery(): void
    {
        foreach ($this->stores as $store) {
            app(TenantExecution::class)->run($store, function () {
                DB::table('sales_orders')->insert(['id' => 1, 'serial_number' => 'SYNTHETIC-ORDER', 'status' => 'with_delivery', 'total' => 100]);
                DB::table('sales_order_deliveries')->insert(['id' => 1, 'sales_order_id' => 1, 'shiply_parcel_code' => 'ORIGINAL-HISTORY', 'shiply_mode' => 'test']);
            });
        }
        Http::fake(fn () => Http::response(['parcel_code' => 'ORIGINAL-HISTORY', 'parcel_status_id' => 6], 200));
        app(ShiplyStatusPoll::class)->execute($this->stores['a']);
        app(ShiplyStatusPoll::class)->execute($this->stores['a']);
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM sales_order_shiply_events')->fetchColumn());
        $this->assertSame('platform_poll', $this->anchors['a']->query('SELECT source FROM sales_order_shiply_events')->fetchColumn());
        $this->assertSame('with_delivery', $this->anchors['a']->query('SELECT status FROM sales_orders WHERE id=1')->fetchColumn());
        $this->assertSame(0, (int) $this->anchors['b']->query('SELECT COUNT(*) FROM sales_order_shiply_events')->fetchColumn());
        Http::assertSentCount(2);
    }

    public function test_a_provider_response_cannot_turn_an_imported_parcel_into_a_new_claim(): void
    {
        app(TenantExecution::class)->run($this->stores['a'], fn () => DB::table('sales_order_deliveries')->insert(['sales_order_id' => 1, 'shiply_parcel_code' => 'IMPORTED-CODE']));
        Http::fake(fn () => Http::response(['parcel_code' => 'IMPORTED-CODE'], 200));
        try {
            $this->parcelCall('a', (string) Str::uuid(), 'POST', '/parcels/create', ['reference_number' => 'RP-NEW']);
            $this->fail();
        } catch (TenantAccessDenied $error) {
            $this->assertSame('shiply_delivery_requires_review', $error->getResponse()->getData(true)['code']);
        }
        $this->assertSame(0, DB::connection('platform')->table('platform_integration_routes')->where('provider', 'shiply-parcel')->count());
    }

    public function test_history_is_read_only_and_uncertain_requests_never_resend(): void
    {
        app(TenantExecution::class)->run($this->stores['a'], fn () => DB::table('sales_order_deliveries')->insert(['sales_order_id' => 1, 'shiply_parcel_code' => 'ORIGINAL-HISTORY']));
        Http::fake(fn () => Http::response(['parcel_code' => 'ORIGINAL-HISTORY', 'status' => 'in_transit'], 200));
        $this->parcelCall('a', (string) Str::uuid(), 'GET', '/parcels/ORIGINAL-HISTORY');
        try {
            $this->parcelCall('a', (string) Str::uuid(), 'GET', '/parcels/cancel/ORIGINAL-HISTORY');
            $this->fail();
        } catch (TenantAccessDenied $e) {
            $this->assertSame('shiply_parcel_not_owned', $e->getResponse()->getData(true)['code']);
        }
        Http::assertSentCount(1);
        Http::fake(fn () => throw new ConnectionException('Synthetic lost acknowledgement'));
        $operation = (string) Str::uuid();
        foreach ([1, 2] as $attempt) {
            try {
                $this->parcelCall('a', $operation, 'POST', '/parcels/create', ['reference_number' => 'RP-UNKNOWN']);
                $this->fail();
            } catch (TenantAccessDenied $e) {
                $this->assertSame('shiply_delivery_requires_review', $e->getResponse()->getData(true)['code']);
            }
        }
        $this->assertSame(1, DB::connection('platform')->table('platform_provider_calls')->where('status', 'unknown')->count());
        $this->request((string) Str::uuid());
        app(TenantExecution::class)->run($this->stores['a'], function () {
            try {
                app(ShiplyService::class)->registerWebhook('test');
                $this->fail();
            } catch (OperationFailed $e) {
                $this->assertSame('shiply_platform_webhook_not_ready', $e->getMessage());
            }
        });
    }
}
