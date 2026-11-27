<?php

namespace Tests\Feature\Phase9;

use App\Events\Support\SupportConversationRead;
use App\Events\Support\SupportMessageCreated;
use App\Tenancy\Runtime\IntegrationConnections;
use App\Tenancy\Runtime\RuntimeScope;
use App\Tenancy\Runtime\SupportRealtime;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Support\Phase8SupportSchema;
use Tests\Support\Phase9RuntimeTestCase;

class SupportRealtimeTest extends Phase9RuntimeTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('platform.storefront_support_enabled', true);
        foreach ($this->stores as $key => $store) {
            Phase8SupportSchema::create($this->anchors[$key]);
            $this->anchors[$key]->exec('ALTER TABLE users ADD COLUMN admin_sections TEXT');
            $this->anchors[$key]->exec("INSERT INTO users(id,name,email,password,type,is_blocked) VALUES(1,'Synthetic staff','staff@example.test','unused','admin',0)");
            app(RuntimeScope::class)->run($store, function () {
                (require base_path('database/migrations/2026_11_22_000004_create_online_store_customer_support_requests.php'))->up();
            });
            $this->create($key);
            app(IntegrationConnections::class)->save($store->id, 'pusher', [
                'app_id' => '123', 'key' => 'shared-key', 'secret' => 'shared-secret', 'cluster' => 'ap2',
            ], true);
        }
    }

    private function staff(string $shop, string $method, string $path = '', array $data = [])
    {
        $this->flushHeaders();

        return $this->json($method, '/api/platform-support/conversations'.$path, $data,
            ['Authorization' => 'Bearer '.$this->tokens[$shop], 'X-Store-ID' => $this->stores[$shop]->id]);
    }

    public function test_staff_reply_is_owned_replay_safe_and_read_does_not_mark_a_later_message_seen(): void
    {
        $token = $this->login();
        $created = $this->callStore('a', 'support', ['context_type' => 'general', 'message' => 'Private customer text',
            'client_message_id' => (string) Str::uuid()], $token)->assertCreated();
        $id = $created->json('conversation.id');
        $data = ['message' => 'Private staff reply', 'client_message_id' => (string) Str::uuid()];
        $this->staff('a', 'GET')->assertOk()->assertJsonCount(1, 'conversations.data');
        $this->staff('b', 'GET')->assertOk()->assertJsonCount(0, 'conversations.data');
        $this->staff('b', 'POST', '/'.$id.'/messages', $data)->assertNotFound();
        $this->staff('a', 'POST', '/'.$id.'/messages', array_replace($data, ['message' => ['invalid']]))->assertStatus(422);
        $first = $this->staff('a', 'POST', '/'.$id.'/messages', $data)->assertCreated()->assertJsonPath('replayed', false)
            ->assertJsonPath('conversation.support_unread_count', 1);
        $this->staff('a', 'POST', '/'.$id.'/messages', $data)->assertOk()->assertJsonPath('replayed', true)
            ->assertJsonPath('support_message.id', $first->json('support_message.id'));
        $this->staff('a', 'POST', '/'.$id.'/messages', array_replace($data, ['message' => 'Changed replay']))->assertStatus(422);
        $this->callStore('a', 'support/'.$id.'/messages', ['message' => 'Later unseen customer message', 'client_message_id' => (string) Str::uuid()], $token)->assertCreated();
        $this->staff('a', 'POST', '/'.$id.'/read', ['last_seen_message_id' => $created->json('message.id')])
            ->assertOk()->assertJsonPath('conversation.support_unread_count', 1);
        $this->staff('a', 'PUT', '/'.$id.'/status', ['status' => 'closed'])->assertOk();
        $this->staff('a', 'POST', '/'.$id.'/messages', ['message' => 'Closed', 'client_message_id' => (string) Str::uuid()])->assertStatus(409);
        $this->anchors['a']->exec("UPDATE users SET admin_sections='[\"inventory\"]' WHERE id=1");
        $this->staff('a', 'GET')->assertForbidden();
    }

    public function test_committed_invalidations_have_no_content_and_only_target_valid_same_shop_sessions(): void
    {
        Event::fake([SupportMessageCreated::class, SupportConversationRead::class]);
        $token = $this->login();
        $foreign = $this->login('b');
        $sender = new class extends SupportRealtime
        {
            public array $sent = [];

            protected function publish(array $settings, array $channels, array $payload): void
            {
                $this->sent[] = [$channels, $payload];
            }
        };
        $this->app->instance(SupportRealtime::class, $sender);
        config()->set('platform_runtime.realtime_delivery_enabled', true);
        $draft = ['context_type' => 'general', 'message' => 'Secret body never on Pusher', 'client_message_id' => (string) Str::uuid()];
        $created = $this->callStore('a', 'support', $draft, $token)->assertCreated();
        $this->assertCount(1, $sender->sent);
        [$channels, $payload] = $sender->sent[0];
        $this->assertCount(2, $channels); // own customer session + own authorized staff
        foreach ($channels as $channel) {
            $this->assertStringNotContainsString('private-support.', $channel);
            $this->assertStringContainsString($this->stores['a']->id, $channel);
            $this->assertStringNotContainsString($this->stores['b']->id, $channel);
        }
        $this->assertSame(['schema', 'store_id', 'event_id', 'type'], array_keys($payload));
        $this->assertStringNotContainsString($draft['message'], json_encode($payload));
        $this->callStore('a', 'support', $draft, $token)->assertOk();
        $this->assertCount(1, $sender->sent);
        $this->callStore('a', 'logout', [], $token)->assertOk();
        $this->staff('a', 'POST', '/'.$created->json('conversation.id').'/messages',
            ['message' => 'Reply after logout', 'client_message_id' => (string) Str::uuid()])->assertCreated();
        $this->assertCount(1, $sender->sent[1][0]); // revoked customer session excluded
        $this->staff('a', 'GET', '', ['source' => 'employee'])->assertForbidden();
        $this->staff('a', 'POST', '/1/typing', [])->assertStatus(503);
        $this->assertFalse(app(TenantContext::class)->active());
        Event::assertNotDispatched(SupportMessageCreated::class);
        Event::assertNotDispatched(SupportConversationRead::class);
    }

    public function test_legacy_admin_paths_and_tokens_do_not_open_platform_chat(): void
    {
        $this->flushHeaders();
        $this->getJson('/api/support/conversations', ['Authorization' => 'Bearer 1|synthetic-old-token'])->assertStatus(503);
        $this->postJson('/api/broadcasting/auth', ['channel_name' => 'private-support.inbox', 'socket_id' => '1.2'],
            ['Authorization' => 'Bearer 1|synthetic-old-token'])->assertStatus(503);
        $this->getJson('/api/platform-support/conversations', ['Authorization' => 'Bearer '.$this->tokens['a']])
            ->assertOk()->assertJsonPath('store_id', $this->stores['a']->id);
        $this->getJson('/api/platform-support/conversations', ['Authorization' => 'Bearer 1|synthetic-old-token',
            'X-Store-ID' => $this->stores['a']->id])->assertUnauthorized();
    }
}
