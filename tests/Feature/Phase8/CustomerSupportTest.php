<?php

namespace Tests\Feature\Phase8;

use App\Events\Support\SupportConversationRead;
use App\Events\Support\SupportMessageCreated;
use App\Services\Support\StoreSupportNotificationService;
use App\Tenancy\TenantConnectionManager;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Support\Phase8CustomerTestCase;
use Tests\Support\Phase8SupportSchema;

class CustomerSupportTest extends Phase8CustomerTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('platform.storefront_support_enabled', true);
        Event::fake([SupportMessageCreated::class, SupportConversationRead::class]);
        $this->app->beforeResolving(StoreSupportNotificationService::class, function () {
            throw new \LogicException('Customer text requests must not resolve external notifications.');
        });
        foreach ($this->stores as $key => $store) {
            Phase8SupportSchema::create($this->anchors[$key]);
            $context = app(TenantContext::class);
            $context->activateOperation($store);
            app(TenantConnectionManager::class)->connect($context);
            try {
                (require base_path('database/migrations/2026_11_22_000004_create_online_store_customer_support_requests.php'))->up();
            } finally {
                DB::purge($context->connectionName());
                $context->clear();
                DB::setDefaultConnection('mysql');
            }
        }
    }

    private function requestSupport(string $method, ?string $token, string $path = '', array $data = [], string $shop = 'a')
    {
        $this->flushHeaders();

        return $this->json($method, '/api/platform/customer/stores/store-'.$shop.'/support'.$path, $data,
            ['X-Store-ID' => $this->stores[$shop]->id, ...($token ? ['Authorization' => 'Bearer '.$token] : [])]);
    }

    private function draft(array $replace = []): array
    {
        return array_replace(['context_type' => 'general', 'message' => 'سؤال تجريبي فقط', 'client_message_id' => (string) Str::uuid()], $replace);
    }

    private function ready(string $shop = 'a'): string
    {
        $this->create($shop);

        return $this->login($shop);
    }

    private function reply(int $conversation = 1, string $shop = 'a'): int
    {
        $query = $this->anchors[$shop]->prepare("INSERT INTO support_messages(support_conversation_id,sender_user_id,sender_type,message_type,body,created_at,updated_at) VALUES(?,999,'support','text','رد دعم تجريبي',?,?)");
        $query->execute([$conversation, now()->toDateTimeString(), now()->toDateTimeString()]);
        $this->anchors[$shop]->exec("UPDATE support_conversations SET requester_unread_count=requester_unread_count+1,last_message='رد دعم تجريبي',last_support_message_at='".now()->toDateTimeString()."' WHERE id=".$conversation);

        return (int) $this->anchors[$shop]->lastInsertId();
    }

    public function test_general_conversation_text_retries_and_customer_reply_read_are_private(): void
    {
        $token = $this->ready();
        $draft = $this->draft();
        $first = $this->requestSupport('POST', $token, data: $draft)->assertCreated()->assertJsonPath('replayed', false)->assertJsonPath('message.mine', true);
        $id = $first->json('conversation.id');
        $this->requestSupport('POST', $token, data: $draft)->assertOk()->assertJsonPath('conversation.id', $id)->assertJsonPath('replayed', true);
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM support_conversations')->fetchColumn());
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM support_messages')->fetchColumn());
        $reply = $this->reply($id);
        $shown = $this->requestSupport('GET', $token, '/'.$id)->assertOk()->assertJsonCount(2, 'messages')->assertJsonPath('messages.1.mine', false)->assertJsonPath('conversation.unread_count', 1);
        $this->assertStringNotContainsString('sender_user_id', $shown->getContent());
        $this->assertStringNotContainsString('assigned_to', $shown->getContent());
        $this->requestSupport('POST', $token, '/'.$id.'/read', ['last_seen_message_id' => $reply])->assertOk()->assertJsonPath('conversation.unread_count', 0);
        Event::assertNotDispatched(SupportMessageCreated::class);
        Event::assertNotDispatched(SupportConversationRead::class);
    }

    public function test_send_replay_does_not_bump_counters_and_rejects_changed_body_even_when_closed(): void
    {
        $token = $this->ready();
        $this->requestSupport('POST', $token, data: $this->draft())->assertCreated();
        $message = ['message' => 'رسالة ثانية', 'client_message_id' => (string) Str::uuid()];
        $this->requestSupport('POST', $token, '/1/messages', $message)->assertCreated();
        $this->anchors['a']->exec("UPDATE support_conversations SET status='closed'");
        $this->requestSupport('POST', $token, '/1/messages', $message)->assertOk()->assertJsonPath('replayed', true);
        $this->requestSupport('POST', $token, '/1/messages', array_replace($message, ['message' => 'Different body']))->assertUnprocessable();
        $this->requestSupport('POST', $token, '/1/messages', ['message' => 'New message', 'client_message_id' => (string) Str::uuid()])->assertStatus(409);
        $this->assertSame(2, (int) $this->anchors['a']->query('SELECT support_unread_count FROM support_conversations')->fetchColumn());
    }

    public function test_product_context_resumes_same_open_thread_and_never_discards_the_new_message(): void
    {
        $token = $this->ready();
        $draft = $this->draft(['context_type' => 'product', 'listing_id' => 1]);
        $this->requestSupport('POST', $token, data: $draft)->assertCreated()->assertJsonPath('conversation.product_name', 'Store A product')->assertJsonPath('resumed', false);
        $this->requestSupport('POST', $token, data: $this->draft(['context_type' => 'product', 'listing_id' => 1, 'message' => 'سؤال جديد']))
            ->assertCreated()->assertJsonPath('conversation.id', 1)->assertJsonPath('resumed', true)->assertJsonPath('message.body', 'سؤال جديد');
        $this->requestSupport('POST', $token, data: array_replace($draft, ['message' => 'changed']))->assertStatus(409);
        $this->anchors['a']->exec("UPDATE online_store_listings SET status='draft'");
        $this->requestSupport('POST', $token, data: $this->draft(['context_type' => 'product', 'listing_id' => 1]))->assertNotFound();
        $this->requestSupport('GET', $token, '/1')->assertOk();
    }

    public function test_two_shops_colliding_ids_accounts_and_employee_threads_stay_isolated(): void
    {
        $a = $this->ready();
        $b = $this->ready('b');
        foreach (['a' => $a, 'b' => $b] as $shop => $token) {
            $this->requestSupport('POST', $token, data: $this->draft(['message' => 'private-'.$shop]), shop: $shop)->assertCreated()->assertJsonPath('conversation.id', 1);
            $this->requestSupport('GET', $token, '/1', shop: $shop)->assertOk()->assertJsonPath('messages.0.body', 'private-'.$shop);
        }
        $this->requestSupport('GET', $a, '/1', shop: 'b')->assertUnauthorized();
        $this->callStore('a', 'register', $this->account(['email' => 'second@example.test', 'phone_number' => '+970599000222']))->assertCreated();
        $second = $this->callStore('a', 'login', ['email' => 'second@example.test', 'password' => 'sample-password'])->assertOk()->json('token');
        $this->requestSupport('GET', $second)->assertOk()->assertJsonCount(0, 'conversations');
        foreach (['GET' => '', 'POST' => '/messages'] as $method => $action) {
            $this->requestSupport($method, $second, '/1'.$action, $method === 'POST' ? ['message' => 'attack', 'client_message_id' => (string) Str::uuid()] : [])->assertNotFound();
        }
        $this->requestSupport('POST', $second, '/1/read', ['last_seen_message_id' => 1])->assertNotFound();
        $this->anchors['a']->exec("UPDATE support_conversations SET source='employee'");
        $this->requestSupport('GET', $a, '/1')->assertNotFound();
    }

    public function test_validation_session_flags_maintenance_and_unapproved_methods_fail_closed(): void
    {
        $token = $this->ready();
        $this->requestSupport('GET', null)->assertUnauthorized();
        $this->requestSupport('GET', $this->tokens['a'])->assertUnauthorized();
        $this->requestSupport('POST', $token, data: $this->draft(['user_id' => 2]))->assertForbidden();
        foreach ([['message' => '   '], ['message' => str_repeat('x', 5001)], ['attachments' => []], ['context_type' => 'employee'], ['listing_id' => 1]] as $invalid) {
            $this->requestSupport('POST', $token, data: $this->draft($invalid))->assertUnprocessable();
        }
        $this->requestSupport('POST', $token, '/1/unapproved')->assertUnauthorized();
        $this->requestSupport('GET', $token, '?after_id=1')->assertUnprocessable();
        config()->set('platform.storefront_support_enabled', false);
        $this->requestSupport('GET', $token)->assertStatus(503);
        config()->set('platform.storefront_support_enabled', true);
        $this->anchors['a']->exec('UPDATE online_store_settings SET maintenance_mode=1');
        $this->requestSupport('GET', $token)->assertForbidden();
        $this->assertFalse(app(TenantContext::class)->active());
    }

    public function test_read_uses_the_last_viewed_message_and_keeps_later_replies_unread(): void
    {
        $token = $this->ready();
        $this->requestSupport('POST', $token, data: $this->draft())->assertCreated();
        $first = $this->reply();
        $second = $this->reply();
        $this->requestSupport('POST', $token, '/1/messages', ['message' => 'رد زبون لا يمحو ردودًا غير مقروءة', 'client_message_id' => (string) Str::uuid()])
            ->assertCreated()->assertJsonPath('conversation.unread_count', 2);
        $this->requestSupport('POST', $token, '/1/read', ['last_seen_message_id' => $first])->assertOk()->assertJsonPath('conversation.unread_count', 1);
        $this->assertNull($this->anchors['a']->query('SELECT read_at FROM support_messages WHERE id='.$second)->fetchColumn());
        $this->requestSupport('POST', $token, '/1/read', ['last_seen_message_id' => $second])->assertOk()->assertJsonPath('conversation.unread_count', 0);
        $this->requestSupport('POST', $token, '/1/read', ['last_seen_message_id' => 9999])->assertNotFound();
    }

    public function test_message_failure_rolls_back_conversation_and_request_identity(): void
    {
        $token = $this->ready();
        $this->anchors['a']->exec("CREATE TRIGGER fail_message BEFORE INSERT ON support_messages BEGIN SELECT RAISE(ABORT,'synthetic failure'); END");
        $this->requestSupport('POST', $token, data: $this->draft())->assertStatus(500);
        foreach (['support_conversations', 'support_messages', 'online_store_customer_support_requests'] as $table) {
            $this->assertSame(0, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM '.$table)->fetchColumn());
        }
    }

    public function test_export_synthetic_support_contract_without_tokens_or_staff_metadata(): void
    {
        $bundle = ['schema' => 1, 'synthetic' => true];
        foreach (['a', 'b'] as $shop) {
            $token = $this->ready($shop);
            $this->flushHeaders();
            $bundle[$shop]['bootstrap'] = $this->getStore($shop, 'bootstrap')->assertOk()->json();
            $bundle[$shop]['created'] = $this->requestSupport('POST', $token, data: $this->draft(['context_type' => 'product', 'listing_id' => 1]), shop: $shop)->assertCreated()->json();
            $this->reply(shop: $shop);
            $bundle[$shop]['inbox'] = $this->requestSupport('GET', $token, shop: $shop)->assertOk()->json();
            $bundle[$shop]['thread'] = $this->requestSupport('GET', $token, '/1', shop: $shop)->assertOk()->json();
        }
        if (getenv('RETAIL_PHASE8_SUPPORT_EXPORT') === '1') {
            file_put_contents(base_path('.phase8/support-contract.json'), json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        }
        $this->assertStringNotContainsString('token', json_encode($bundle));
        $this->assertStringNotContainsString('sender_user_id', json_encode($bundle));
        $this->assertStringNotContainsString('assigned_to', json_encode($bundle));
    }

    public function test_message_pagination_is_stable_and_unknown_attachment_urls_never_leave_the_boundary(): void
    {
        $token = $this->ready();
        $this->requestSupport('POST', $token, data: $this->draft())->assertCreated();
        for ($i = 0; $i < 42; $i++) {
            $this->reply();
        }
        $this->anchors['a']->exec("UPDATE support_messages SET message_type='image',body=NULL WHERE id=43");
        $this->requestSupport('GET', $token, '/1')->assertOk()->assertJsonPath('has_more', true)->assertJsonPath('messages.0.id', 4)
            ->assertJsonPath('messages.39.message_type', 'image')->assertJsonMissingPath('messages.39.attachments');
        $this->requestSupport('GET', $token, '/1?before_id=4')->assertOk()->assertJsonPath('has_more', false)->assertJsonCount(3, 'messages');
        for ($i = 0; $i < 20; $i++) {
            $this->requestSupport('POST', $token, data: $this->draft())->assertCreated();
        }
        $this->requestSupport('GET', $token)->assertOk()->assertJsonCount(20, 'conversations')->assertJsonPath('has_more', true);
        $this->requestSupport('GET', $token, '?before_id=2')->assertOk()->assertJsonCount(1, 'conversations')->assertJsonPath('has_more', false);
    }

    public function test_send_rate_limits_new_messages_but_allows_an_identical_receipt_retry(): void
    {
        $token = $this->ready();
        $draft = $this->draft();
        $this->requestSupport('POST', $token, data: $draft)->assertCreated();
        for ($i = 0; $i < 29; $i++) {
            $this->anchors['a']->exec("INSERT INTO support_messages(support_conversation_id,sender_user_id,sender_type,message_type,body,created_at) VALUES(1,1,'store_customer','text','rate fixture','".now()->toDateTimeString()."')");
        }
        $this->requestSupport('POST', $token, '/1/messages', ['message' => 'new message', 'client_message_id' => (string) Str::uuid()])->assertStatus(429);
        $this->requestSupport('POST', $token, data: $draft)->assertOk()->assertJsonPath('replayed', true);
        $this->requestSupport('POST', $token, '/1/messages', ['message' => $draft['message'], 'client_message_id' => $draft['client_message_id']])->assertOk();
    }
}
