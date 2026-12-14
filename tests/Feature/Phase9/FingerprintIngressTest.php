<?php

namespace Tests\Feature\Phase9;

use App\Models\AppSetting;
use App\Tenancy\Operations\TenantExecution;
use App\Tenancy\Runtime\IntegrationConnections;
use App\Tenancy\Runtime\TaskHandlers;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\EmployeeWorkspaceSchema;
use Tests\Support\Phase9RuntimeTestCase;

class FingerprintIngressTest extends Phase9RuntimeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach ($this->stores as $key => $store) {
            EmployeeWorkspaceSchema::create($this->anchors[$key]);
            app(IntegrationConnections::class)->save($store->id, 'fingerprint', ['device_serial' => 'SYNTHETIC-'.strtoupper($key), 'webhook_secret' => str_repeat($key, 40)], true);
            app(TenantExecution::class)->run($store, function () use ($key) {
                AppSetting::set(AppSetting::KEY_ATTENDANCE_FINGERPRINT_ENABLED, '1');
                AppSetting::set(AppSetting::KEY_FINGERPRINT_SYNC_MODE, 'push');
                DB::table('attendance_devices')->insert(['id' => 1, 'name' => 'Synthetic clock', 'serial_number' => 'SYNTHETIC-'.strtoupper($key), 'is_active' => true, 'sync_mode' => 'push']);
            });
        }
    }

    private function ingest(string $shop = 'a', ?string $secret = null, string $sn = 'SYNTHETIC-A', string $body = '123 2026-12-02 08:00:00 0 1'): TestResponse
    {
        $this->flushHeaders();

        return $this->call('POST', '/api/platform/fingerprint/'.$this->stores[$shop]->id.'/iclock/cdata?SN='.$sn.'&table=ATTLOG', [], [], [],
            ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_ADMS_TOKEN' => $secret ?? str_repeat('a', 40), 'CONTENT_TYPE' => 'text/plain'], $body);
    }

    public function test_clock_is_authenticated_before_a_tenant_is_opened_and_receipts_deduplicate_batches(): void
    {
        $connections = [];
        DB::listen(function ($query) use (&$connections) {
            $connections[] = $query->connectionName;
        });
        $this->ingest(secret: 'wrong')->assertUnauthorized();
        $this->assertSame([], array_values(array_filter($connections, fn ($name) => str_starts_with($name, 'tenant_'))));
        $this->ingest()->assertOk()->assertSeeText('OK')->assertHeader('X-Store-ID', $this->stores['a']->id);
        $this->ingest()->assertOk();
        $this->ingest(body: "123 2026-12-02 08:00:00 0 1\n")->assertOk();
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM fingerprint_raw_logs')->fetchColumn());
        $this->assertSame(0, (int) $this->anchors['b']->query('SELECT COUNT(*) FROM fingerprint_raw_logs')->fetchColumn());
        $payload = json_decode($this->anchors['a']->query('SELECT raw_payload FROM fingerprint_raw_logs')->fetchColumn(), true);
        $this->assertSame($this->stores['a']->id, $payload['platform_store_id']);
        $this->ingest('b')->assertUnauthorized();
        $this->ingest('a', sn: 'SYNTHETIC-B')->assertUnauthorized();
        $this->assertFalse(app(TenantContext::class)->active());
        $this->assertSame('mysql', DB::getDefaultConnection());
    }

    public function test_pending_processor_ignores_imported_logs_and_duplicate_device_claims_fail_closed(): void
    {
        $this->ingest()->assertOk();
        $this->anchors['a']->exec("UPDATE fingerprint_raw_logs SET processing_status='pending'");
        app(TenantExecution::class)->run($this->stores['a'], fn () => DB::table('fingerprint_raw_logs')->insert(['attendance_device_id' => 1, 'device_user_id' => '246', 'scan_time' => '2026-12-01 08:00:00', 'status' => '0', 'verify_type' => '1', 'raw_payload' => '{}', 'processing_status' => 'pending']));
        app(TaskHandlers::class)->execute($this->stores['a'], (object) ['task' => 'fingerprint:process-pending'], []);
        $this->assertSame('pending', $this->anchors['a']->query("SELECT processing_status FROM fingerprint_raw_logs WHERE device_user_id='246'")->fetchColumn());
        $this->assertSame('ignored', $this->anchors['a']->query("SELECT processing_status FROM fingerprint_raw_logs WHERE device_user_id='123'")->fetchColumn());
        app(IntegrationConnections::class)->save($this->stores['b']->id, 'fingerprint', ['device_serial' => 'SYNTHETIC-A', 'webhook_secret' => str_repeat('a', 40)], true);
        $this->ingest()->assertUnauthorized();
        $this->assertFalse(app(TenantContext::class)->active());
    }

    public function test_standard_clock_requires_explicit_serial_and_source_binding_before_opening_a_tenant(): void
    {
        $url = '/iclock/cdata?SN=SYNTHETIC-A&table=ATTLOG';
        $server = ['REMOTE_ADDR' => '192.0.2.10', 'CONTENT_TYPE' => 'text/plain'];
        $body = '123 2026-12-02 08:00:00 0 1';
        $connections = [];
        DB::listen(function ($query) use (&$connections) { $connections[] = $query->connectionName; });
        $this->call('POST', $url, [], [], [], $server, $body)->assertUnauthorized();
        $this->assertSame([], array_values(array_filter($connections, fn ($name) => str_starts_with($name, 'tenant_'))));

        app(IntegrationConnections::class)->save($this->stores['a']->id, 'fingerprint', [
            'device_serial' => 'SYNTHETIC-A', 'webhook_secret' => str_repeat('a', 40), 'adms_source_ip' => '192.0.2.10',
        ], true);
        $connections = [];
        $this->call('POST', $url, [], [], [], ['REMOTE_ADDR' => '192.0.2.11', 'HTTP_X_FORWARDED_FOR' => '192.0.2.10'], $body)->assertUnauthorized();
        $this->assertSame([], array_values(array_filter($connections, fn ($name) => str_starts_with($name, 'tenant_'))));
        $this->call('POST', $url, [], [], [], $server + ['HTTP_X_STORE_ID' => $this->stores['b']->id], $body)->assertForbidden();
        // Exercise the production HTTP authorization boundary, not CLI privileges.
        $console = new \ReflectionProperty($this->app, 'isRunningInConsole');
        $opens = 0;
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\ConnectionEstablished::class, function ($event) use (&$opens) {
            if (str_starts_with($event->connection->getName(), 'tenant_')) {
                $opens++;
            }
        });
        $previous = $console->getValue($this->app);
        $console->setValue($this->app, false);
        try {
            $this->call('POST', $url, [], [], [], $server, $body)->assertOk()->assertSeeText('OK')->assertHeader('X-Store-ID', $this->stores['a']->id);
            $this->assertSame(1, $opens, 'Receipt and processing must share one tenant connection.');
        } finally {
            $console->setValue($this->app, $previous);
        }
        $this->call('POST', $url, [], [], [], $server, $body)->assertOk();
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM fingerprint_raw_logs')->fetchColumn());
        $this->assertSame(0, (int) $this->anchors['b']->query('SELECT COUNT(*) FROM fingerprint_raw_logs')->fetchColumn());
        $this->call('GET', '/iclock/getrequest?SN=SYNTHETIC-A', [], [], [], $server)->assertOk();
        $this->assertSame('ignored', $this->anchors['a']->query('SELECT processing_status FROM fingerprint_raw_logs')->fetchColumn());
        $this->call('GET', '/iclock/cdata?SN=SYNTHETIC-A&options=all', [], [], [], $server)->assertOk()->assertSeeText('GET OPTION FROM');
        $this->call('GET', '/iclock/cdata?SN[]=SYNTHETIC-A', [], [], [], $server)->assertUnauthorized();
        $this->assertFalse(app(TenantContext::class)->active());

        app(IntegrationConnections::class)->save($this->stores['b']->id, 'fingerprint', [
            'device_serial' => 'SYNTHETIC-A', 'webhook_secret' => str_repeat('b', 40), 'adms_source_ip' => '192.0.2.10',
        ], true);
        $connections = [];
        $this->call('POST', $url, [], [], [], $server, $body)->assertUnauthorized();
        $this->assertSame([], array_values(array_filter($connections, fn ($name) => str_starts_with($name, 'tenant_'))));
    }
}
