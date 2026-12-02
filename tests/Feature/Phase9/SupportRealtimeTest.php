<?php

namespace Tests\Feature\Phase9;

use App\Events\Support\SupportConversationRead;
use App\Events\Support\SupportMessageCreated;
use App\Tenancy\Runtime\IntegrationConnections;
use App\Tenancy\Runtime\RuntimeScope;
use App\Tenancy\Runtime\SupportRealtime;
use App\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\Phase8SupportSchema;
use Tests\Support\Phase9RuntimeTestCase;

class SupportRealtimeTest extends Phase9RuntimeTestCase
{
    private string $imageRoot;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('platform.storefront_support_enabled', true);
        config()->set('platform.storefront_images_enabled', true);
        $this->imageRoot = 'F:/retail-platform-build-cache/customer-support-image-tests/'.Str::uuid();
        config()->set('tenant_operations.files_root', $this->imageRoot.'/files');
        config()->set('tenant_operations.backup_root', $this->imageRoot.'/backups');
        foreach ($this->stores as $key => $store) {
            Phase8SupportSchema::create($this->anchors[$key]);
            $this->anchors[$key]->exec('ALTER TABLE users ADD COLUMN admin_sections TEXT');
            $this->anchors[$key]->exec("INSERT INTO users(id,name,email,password,type,is_blocked) VALUES(1,'Synthetic staff','staff@example.test','unused','admin',0)");
            app(RuntimeScope::class)->run($store, function () {
                (require base_path('database/migrations/2026_11_22_000004_create_online_store_customer_support_requests.php'))->up();
                (require base_path('database/migrations/2026_11_23_000008_create_online_store_customer_images.php'))->up();
            });
            $this->create($key);
            app(IntegrationConnections::class)->save($store->id, 'pusher', [
                'app_id' => '123', 'key' => 'shared-key', 'secret' => 'shared-secret', 'cluster' => 'ap2',
            ], true);
        }
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->imageRoot) && is_dir($this->imageRoot)) {
                $resolved = str_replace('\\', '/', realpath($this->imageRoot));
                if (! preg_match('~^F:/retail-platform-build-cache/customer-support-image-tests/[a-f0-9-]{36}$~D', $resolved)
                    || is_link($this->imageRoot)) {
                    throw new \LogicException('Unsafe chat-image fixture cleanup.');
                }
                File::deleteDirectory($resolved);
            }
        } finally {
            parent::tearDown();
        }
    }

    private function staffImage(int $id, string $requestId, string $shop = 'a', string $body = 'Private image', ?UploadedFile $file = null)
    {
        $this->flushHeaders();

        return $this->call('POST', '/api/platform-support/conversations/'.$id.'/messages',
            ['message' => $body, 'client_message_id' => $requestId], [],
            ['attachments' => [$file ?? UploadedFile::fake()->image('photo.png', 4, 4)]],
            ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_STORE_ID' => $this->stores[$shop]->id,
                'HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens[$shop]]);
    }

    public function test_private_documents_and_engagement_remain_with_the_customer_and_shop(): void
    {
        $token = $this->login();
        $id = $this->callStore('a', 'support', ['context_type' => 'general', 'message' => 'Media thread', 'client_message_id' => (string) Str::uuid()], $token)->assertCreated()->json('conversation.id');
        $request = (string) Str::uuid();
        $file = fn () => UploadedFile::fake()->createWithContent('document.pdf', "%PDF-1.4\nSynthetic private document\n%%EOF");
        $created = $this->staffImage($id, $request, file: $file())->assertCreated()->assertJsonPath('support_message.message_type', 'document')->assertJsonPath('support_message.attachments.0.type', 'document');
        $this->staffImage($id, $request, file: $file())->assertOk()->assertJsonPath('replayed', true);
        $this->flushHeaders();
        $this->get($created->json('support_message.attachments.0.url'), ['Accept' => 'application/json'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $show = function () use ($id, $token) {
            $this->flushHeaders();

            return $this->getJson('/api/platform/customer/stores/store-a/support/'.$id, ['Authorization' => 'Bearer '.$token, 'X-Store-ID' => $this->stores['a']->id])->assertOk();
        };
        $this->staff('a', 'POST', '/'.$id.'/typing', ['is_typing' => true])->assertOk();
        $show()->assertJsonPath('typing.is_typing', true);
        $this->staff('a', 'POST', '/'.$id.'/presence')->assertOk();
        $show()->assertJsonPath('conversation.support_is_online', true);
        $message = $created->json('support_message.id');
        $this->staff('a', 'POST', '/'.$id.'/messages/'.$message.'/reaction', ['reaction' => '👍'])->assertOk()->assertJsonPath('support_message.my_reaction', '👍');
        $this->callStore('a', 'support/'.$id.'/messages/'.$message.'/reaction', ['reaction' => '❤️'], $token)->assertOk()->assertJsonCount(2, 'messages.1.reactions');
        $this->callStore('a', 'support/'.$id.'/messages/'.$message.'/reaction', ['reaction' => null], $token)->assertOk()->assertJsonCount(1, 'messages.1.reactions');
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM support_message_reactions')->fetchColumn());
        $this->assertSame(0, (int) $this->anchors['b']->query('SELECT COUNT(*) FROM support_message_reactions')->fetchColumn());
        $this->staff('b', 'POST', '/'.$id.'/messages/'.$message.'/reaction', ['reaction' => '👍'])->assertNotFound();
        $this->travel(76)->seconds();
        $show()->assertJsonPath('conversation.support_is_online', false)->assertJsonPath('typing', []);
    }

    public function test_staff_image_reply_is_private_visible_to_its_customer_and_replay_safe(): void
    {
        $token = $this->login();
        $id = $this->callStore('a', 'support', ['context_type' => 'general', 'message' => 'Private image question',
            'client_message_id' => (string) Str::uuid()], $token)->assertCreated()->json('conversation.id');
        $requestId = (string) Str::uuid();
        $first = $this->staffImage($id, $requestId)->assertCreated()->assertJsonPath('replayed', false)
            ->assertJsonPath('support_message.message_type', 'image')->assertJsonCount(1, 'support_message.attachments');
        $this->staffImage($id, $requestId)->assertOk()->assertJsonPath('replayed', true)
            ->assertJsonPath('support_message.id', $first->json('support_message.id'));
        $this->staffImage($id, $requestId, body: 'Changed')->assertStatus(409);
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM online_store_customer_images')->fetchColumn());
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT requester_unread_count FROM support_conversations')->fetchColumn());
        $this->staff('a', 'GET', '/'.$id)->assertJsonCount(1, 'messages.data.0.attachments');
        $this->flushHeaders();
        $shown = $this->getJson('/api/platform/customer/stores/store-a/support/'.$id,
            ['Authorization' => 'Bearer '.$token, 'X-Store-ID' => $this->stores['a']->id])->assertOk()
            ->assertJsonPath('messages.1.mine', false)->assertJsonCount(1, 'messages.1.images');
        $imageId = $shown->json('messages.1.images.0.id');
        $this->flushHeaders();
        $this->get('/api/platform/customer/stores/store-a/images/'.$imageId,
            ['Authorization' => 'Bearer '.$token, 'X-Store-ID' => $this->stores['a']->id])->assertOk()->assertHeader('Content-Type', 'image/png');
        $url = $first->json('support_message.attachments.0.url');
        $this->flushHeaders();
        $this->get($url, ['Accept' => 'application/json'])->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->flushHeaders();
        $this->get(str_replace($this->stores['a']->id, $this->stores['b']->id, $url), ['Accept' => 'application/json'])->assertNotFound();
        $this->staff('a', 'PUT', '/'.$id.'/status', ['status' => 'closed'])->assertOk();
        $this->staffImage($id, $requestId)->assertOk()->assertJsonPath('replayed', true);
        $this->staffImage($id, (string) Str::uuid())->assertStatus(409);
    }

    public function test_customer_image_is_visible_only_to_authorized_same_store_support_and_invalid_uploads_leave_no_rows(): void
    {
        $token = $this->login();
        $id = $this->callStore('a', 'support', ['context_type' => 'general', 'message' => 'Question',
            'client_message_id' => (string) Str::uuid()], $token)->assertCreated()->json('conversation.id');
        $this->flushHeaders();
        $this->call('POST', '/api/platform/customer/stores/store-a/support/'.$id.'/images',
            ['client_request_id' => (string) Str::uuid()], [], ['image' => UploadedFile::fake()->image('customer.png', 4, 4)],
            ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_STORE_ID' => $this->stores['a']->id,
                'HTTP_AUTHORIZATION' => 'Bearer '.$token])->assertCreated();
        $this->staff('a', 'GET', '/'.$id)->assertOk()->assertJsonCount(1, 'messages.data.0.attachments');
        $this->staffImage($id, (string) Str::uuid(), 'b')->assertNotFound();
        $this->staffImage($id, (string) Str::uuid(), file: UploadedFile::fake()->createWithContent('active.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'))->assertStatus(422);
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM online_store_customer_images')->fetchColumn());
        $this->assertSame(2, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM support_messages')->fetchColumn());
        $this->anchors['a']->exec("UPDATE users SET admin_sections='[\"inventory\"]' WHERE id=1");
        $this->staffImage($id, (string) Str::uuid())->assertForbidden();
        $this->staff('a', 'GET', '/'.$id)->assertForbidden();
    }

    public function test_failed_staff_image_transaction_removes_its_file_and_message(): void
    {
        $token = $this->login();
        $id = $this->callStore('a', 'support', ['context_type' => 'general', 'message' => 'Question',
            'client_message_id' => (string) Str::uuid()], $token)->assertCreated()->json('conversation.id');
        $this->app->instance(SupportRealtime::class, new class extends SupportRealtime
        {
            public function changed(string $storeId, int $customerId, string $source = 'online_store'): void
            {
                throw new \RuntimeException('Synthetic failure before commit.');
            }
        });
        $this->staffImage($id, (string) Str::uuid())->assertStatus(500);
        $this->assertSame(0, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM online_store_customer_images')->fetchColumn());
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM support_messages')->fetchColumn());
        $this->assertCount(0, File::allFiles($this->imageRoot.'/files'));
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
        $this->staff('a', 'POST', '/1/typing', [])->assertUnprocessable();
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
