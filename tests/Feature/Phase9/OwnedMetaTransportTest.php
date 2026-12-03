<?php

namespace Tests\Feature\Phase9;

use App\Models\SocialContact;
use App\Models\SocialConversation;
use App\Tenancy\Operations\OperationFailed;
use App\Tenancy\Operations\TenantExecution;
use App\Tenancy\Runtime\IntegrationConnections;
use App\Tenancy\Runtime\OwnedMetaTransport;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\EmployeeWorkspaceSchema;
use Tests\Support\Phase9RuntimeTestCase;

class OwnedMetaTransportTest extends Phase9RuntimeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (! Schema::connection('platform')->hasTable('platform_provider_calls')) {
            (require database_path('platform-migrations/2026_12_02_000002_create_platform_provider_calls.php'))->up();
        }
        config()->set('platform_runtime.meta_writes_enabled', true);
        foreach ($this->stores as $key => $store) {
            EmployeeWorkspaceSchema::create($this->anchors[$key]);
            app(IntegrationConnections::class)->save($store->id, 'meta', ['page_id' => '111', 'page_access_token' => 'synthetic-page-token',
                'app_secret' => '', 'verify_token' => 'synthetic-verify', 'receive_mode' => 'poll'], true);
            app(TenantExecution::class)->run($store, function () use ($key) {
                $contact = SocialContact::create(['channel' => 'facebook', 'external_id' => $key === 'a' ? '99' : '88', 'name' => 'Synthetic social contact']);
                SocialConversation::create(['social_contact_id' => $contact->id, 'channel' => 'facebook', 'status' => 'open']);
            });
        }
    }

    private function request(string $operation): void
    {
        $request = Request::create('/api/social/conversations/facebook/1/send', 'POST');
        $request->headers->set('X-Operation-ID', $operation);
        $this->app->instance('request', $request);
    }

    private function send(string $shop, string $operation, string $text = 'Synthetic private message')
    {
        $this->request($operation);

        return app(TenantExecution::class)->run($this->stores[$shop], fn () => app(OwnedMetaTransport::class)->post(
            OwnedMetaTransport::endpoint('111/messages'), ['recipient' => ['id' => '99'], 'message' => ['text' => $text], 'messaging_type' => 'RESPONSE']));
    }

    public function test_send_receipt_survives_tenant_rollback_without_sending_twice(): void
    {
        Http::fake(fn () => Http::response(['message_id' => 'synthetic-meta-receipt'], 200));
        $operation = (string) Str::uuid();
        $this->request($operation);
        try {
            app(TenantExecution::class)->run($this->stores['a'], fn ($db) => $db->transaction(function () {
                app(OwnedMetaTransport::class)->post(OwnedMetaTransport::endpoint('111/messages'), ['recipient' => ['id' => '99'], 'message' => ['text' => 'Synthetic private message'], 'messaging_type' => 'RESPONSE']);
                throw new \RuntimeException('Synthetic tenant rollback');
            }));
        } catch (\RuntimeException $error) {
            $this->assertSame('Synthetic tenant rollback', $error->getMessage());
        }
        $this->assertSame('synthetic-meta-receipt', $this->send('a', $operation)->json('message_id'));
        Http::assertSentCount(1);
        $receipt = DB::connection('platform')->table('platform_provider_calls')->first();
        $this->assertSame('succeeded', $receipt->status);
        $this->assertStringNotContainsString('Synthetic private message', $receipt->encrypted_request);
        try {
            $this->send('a', $operation, 'Changed message');
            $this->fail('Changed payload must not reuse an acknowledged operation.');
        } catch (OperationFailed $error) {
            $this->assertSame('meta_operation_conflict', $error->getMessage());
        }
        try {
            $this->send('b', (string) Str::uuid());
            $this->fail('Another shop must not send to this conversation.');
        } catch (OperationFailed $error) {
            $this->assertSame('meta_conversation_required', $error->getMessage());
        }
        Http::assertSentCount(1);
    }

    public function test_unknown_delivery_does_not_retry_the_provider(): void
    {
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;
            throw new ConnectionException('Synthetic acknowledgement loss');
        });
        $operation = (string) Str::uuid();
        for ($retry = 0; $retry < 2; $retry++) {
            try {
                $this->send('a', $operation);
                $this->fail('Unknown delivery must remain unresolved.');
            } catch (OperationFailed $error) {
                $this->assertSame('meta_delivery_unknown', $error->getMessage());
            }
        }
        $this->assertSame(1, $attempts);
        $this->assertSame('unknown', DB::connection('platform')->table('platform_provider_calls')->value('status'));
    }

    public function test_success_without_a_matching_acknowledgement_remains_unknown_and_is_not_sent_again(): void
    {
        Http::fake(fn () => Http::response(['message_id' => 'synthetic-receipt', 'recipient_id' => '88'], 200));
        $operation = (string) Str::uuid();
        for ($retry = 0; $retry < 2; $retry++) {
            try {
                $this->send('a', $operation);
                $this->fail('An acknowledgement for another recipient must not mark this message sent.');
            } catch (OperationFailed $error) {
                $this->assertSame('meta_delivery_unknown', $error->getMessage());
            }
        }
        Http::assertSentCount(1);
        $this->assertSame('unknown', DB::connection('platform')->table('platform_provider_calls')->value('status'));
    }
}
