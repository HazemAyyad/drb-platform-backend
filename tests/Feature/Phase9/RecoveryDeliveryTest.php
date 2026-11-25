<?php

namespace Tests\Feature\Phase9;

use App\Tenancy\Runtime\ExternalDelivery;
use App\Tenancy\Runtime\IntegrationConnections;
use App\Tenancy\Runtime\RuntimeScope;
use App\Tenancy\Runtime\TaskRuns;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Phase9RuntimeTestCase;

class RecoveryDeliveryTest extends Phase9RuntimeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('platform.storefront_recovery_enabled', true);
        config()->set('platform_runtime.external_delivery_enabled', true);
        config()->set('app.url', 'https://platform.example');
        foreach ($this->stores as $store) {
            app(RuntimeScope::class)->run($store, fn () => (require base_path('database/migrations/2026_11_22_000006_create_online_store_customer_recovery.php'))->up());
        }
        app(IntegrationConnections::class)->save($this->stores['a']->id, 'smtp', [
            'host' => 'smtp.example.test', 'port' => 465, 'username' => 'sender@example.test',
            'password' => 'synthetic-password', 'from_address' => 'sender@example.test', 'from_name' => 'Synthetic platform',
        ], true);
    }

    private function requestCode(): object
    {
        $this->create('a');
        $this->callStore('a', 'recovery/request', ['email' => 'customer@example.test'])->assertOk();

        return app(TaskRuns::class)->create($this->stores['a']->id, 'runtime.recovery-mail', 'recovery:1', ['outbox_id' => 1]);
    }

    public function test_mail_uses_only_this_store_and_erases_sensitive_material_after_receipt(): void
    {
        $run = $this->requestCode();
        $transport = \Mockery::mock(ExternalDelivery::class);
        $transport->shouldReceive('mail')->once()->withArgs(function ($settings, $to, $subject, $body) {
            $this->assertSame('sender@example.test', $settings['from_address']);
            $this->assertSame('customer@example.test', $to);
            $this->assertStringContainsString('/s/store-a/account/recovery?store_id='.$this->stores['a']->id, $body);
            $this->assertStringNotContainsString($this->stores['b']->id, $body);

            return true;
        });
        $this->app->instance(ExternalDelivery::class, $transport);
        app(TaskRuns::class)->execute($run->store_id, $run->id);
        app(TaskRuns::class)->execute($run->store_id, $run->id);
        $this->assertSame('sent', $this->anchors['a']->query('SELECT status FROM online_store_customer_recovery_outbox')->fetchColumn());
        $this->assertNull($this->anchors['a']->query('SELECT encrypted_payload FROM online_store_customer_recovery_outbox')->fetchColumn());
        $this->assertSame(0, (int) $this->anchors['b']->query('SELECT COUNT(*) FROM online_store_customer_recovery_outbox')->fetchColumn());
    }

    public function test_expired_or_changed_credentials_never_send_the_old_code(): void
    {
        $run = $this->requestCode();
        $transport = \Mockery::mock(ExternalDelivery::class);
        $transport->shouldNotReceive('mail');
        $this->app->instance(ExternalDelivery::class, $transport);
        $this->anchors['a']->exec("UPDATE users SET password='changed-after-request'");
        app(TaskRuns::class)->execute($run->store_id, $run->id);
        $this->assertSame('expired', $this->anchors['a']->query('SELECT status FROM online_store_customer_recovery_outbox')->fetchColumn());
        $this->assertNull($this->anchors['a']->query('SELECT encrypted_payload FROM online_store_customer_recovery_outbox')->fetchColumn());
    }

    public function test_lost_smtp_receipt_stays_unknown_and_does_not_resend(): void
    {
        $run = $this->requestCode();
        $transport = \Mockery::mock(ExternalDelivery::class);
        $transport->shouldReceive('mail')->once()->andThrow(new \RuntimeException('SMTP password=must-not-log'));
        $this->app->instance(ExternalDelivery::class, $transport);
        app(TaskRuns::class)->execute($run->store_id, $run->id);
        app(TaskRuns::class)->execute($run->store_id, $run->id);
        $row = DB::connection('platform')->table('platform_task_runs')->where('id', $run->id)->first();
        $this->assertSame('unknown', $row->status);
        $this->assertSame('recovery_delivery_unknown', $row->error_code);
        $this->assertSame('unknown', $this->anchors['a']->query('SELECT status FROM online_store_customer_recovery_outbox')->fetchColumn());
    }

    public function test_dispatcher_picks_only_pending_outbox_of_configured_store_once(): void
    {
        $this->create('a');
        $this->callStore('a', 'recovery/request', ['email' => 'customer@example.test'])->assertOk();
        // No legacy scheduled command is due at this non-hour boundary.
        $at = CarbonImmutable::parse('2026-11-24 10:17:00', 'UTC');
        $this->assertSame(1, app(TaskRuns::class)->dispatchDue($at)['queued']);
        $this->assertSame(0, app(TaskRuns::class)->dispatchDue($at)['queued']);
        $this->assertSame(1, DB::connection('platform')->table('platform_jobs')->count());
        $this->assertSame($this->stores['a']->id, DB::connection('platform')->table('platform_task_runs')->value('store_id'));
    }
}
