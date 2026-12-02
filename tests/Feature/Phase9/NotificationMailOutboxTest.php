<?php

namespace Tests\Feature\Phase9;

use App\Models\User;
use App\Tenancy\Operations\OperationFailed;
use App\Tenancy\Operations\TenantExecution;
use App\Tenancy\Runtime\ExternalDelivery;
use App\Tenancy\Runtime\IntegrationConnections;
use App\Tenancy\Runtime\NotificationMailOutbox;
use App\Tenancy\Runtime\RuntimeScope;
use App\Tenancy\Runtime\TaskRuns;
use Illuminate\Support\Facades\DB;
use Tests\Support\EmployeeWorkspaceSchema;
use Tests\Support\Phase9RuntimeTestCase;

class NotificationMailOutboxTest extends Phase9RuntimeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        foreach ($this->stores as $key => $store) {
            EmployeeWorkspaceSchema::create($this->anchors[$key]);
            app(TenantExecution::class)->run($store, function () {
                (require database_path('migrations/2026_12_02_000001_create_platform_mail_outbox_table.php'))->up();
                User::forceCreate(['id' => 10, 'name' => 'Synthetic staff', 'email' => 'staff@example.test', 'type' => 'admin', 'password' => 'unused', 'is_blocked' => false]);
            });
            app(IntegrationConnections::class)->save($store->id, 'smtp', ['host' => 'smtp.example.test', 'port' => 465, 'username' => 'staff', 'password' => 'synthetic-secret', 'from_address' => 'sender@example.test', 'from_name' => 'Synthetic shop'], true);
        }
    }

    private function queue(string $shop = 'a'): string
    {
        return app(RuntimeScope::class)->run($this->stores[$shop], fn ($db) => $db->transaction(fn () => app(NotificationMailOutbox::class)->user(User::findOrFail(10), 'Synthetic reminder', 'Private task body')));
    }

    public function test_tenant_commit_keeps_mail_encrypted_and_sends_once_through_its_sender(): void
    {
        $id = $this->queue();
        $this->assertStringNotContainsString('Private task body', $this->anchors['a']->query('SELECT encrypted_payload FROM platform_mail_outbox')->fetchColumn());
        $this->assertSame(0, (int) $this->anchors['b']->query('SELECT COUNT(*) FROM platform_mail_outbox')->fetchColumn());
        $delivery = new class extends ExternalDelivery
        {
            public array $sent = [];

            public function mail(array $config, string $to, string $subject, string $body): void
            {
                $this->sent[] = [$config['from_address'], $to, $subject, $body];
            }
        };
        $this->app->instance(ExternalDelivery::class, $delivery);
        $this->assertSame(0, app(NotificationMailOutbox::class)->dispatch($this->stores['a']));
        config()->set('platform_runtime.external_delivery_enabled', true);
        $this->assertSame(1, app(NotificationMailOutbox::class)->dispatch($this->stores['a']));
        $this->assertSame(0, app(NotificationMailOutbox::class)->dispatch($this->stores['a']));
        $run = DB::connection('platform')->table('platform_task_runs')->where('task', 'runtime.notification-mail')->first();
        app(TaskRuns::class)->execute($run->store_id, $run->id);
        app(TaskRuns::class)->execute($run->store_id, $run->id);
        $this->assertCount(1, $delivery->sent);
        $this->assertStringStartsWith($this->stores['a']->name, $delivery->sent[0][2]);
        $this->assertSame('sent', $this->anchors['a']->query('SELECT status FROM platform_mail_outbox')->fetchColumn());
        $this->assertNull($this->anchors['a']->query('SELECT encrypted_payload FROM platform_mail_outbox')->fetchColumn());
        try {
            app(NotificationMailOutbox::class)->deliver($this->stores['b'], ['outbox_id' => $id]);
            $this->fail();
        } catch (OperationFailed $e) {
            $this->assertSame('mail_outbox_unavailable', $e->getMessage());
        }
    }

    public function test_lost_smtp_ack_is_unknown_and_rollbacks_leave_no_delivery_to_retry(): void
    {
        try {
            app(RuntimeScope::class)->run($this->stores['a'], fn ($db) => $db->transaction(function () {
                app(NotificationMailOutbox::class)->user(User::findOrFail(10), 'Rollback', 'private');
                throw new \RuntimeException('synthetic rollback');
            }));
        } catch (\RuntimeException) {
        }
        $this->assertSame(0, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM platform_mail_outbox')->fetchColumn());
        $id = $this->queue();
        config()->set('platform_runtime.external_delivery_enabled', true);
        $delivery = new class extends ExternalDelivery
        {
            public int $attempts = 0;

            public function mail(array $config, string $to, string $subject, string $body): void
            {
                $this->attempts++;
                throw new \RuntimeException('Provider accepted then connection failed');
            }
        };
        $this->app->instance(ExternalDelivery::class, $delivery);
        foreach ([1, 2] as $attempt) {
            try {
                app(NotificationMailOutbox::class)->deliver($this->stores['a'], ['outbox_id' => $id]);
                $this->fail();
            } catch (OperationFailed $e) {
                $this->assertSame('mail_delivery_unknown', $e->getMessage());
            }
        }
        $this->assertSame(1, $delivery->attempts);
        $this->assertSame('unknown',$this->anchors['a']->query('SELECT status FROM platform_mail_outbox')->fetchColumn());
    }
}
