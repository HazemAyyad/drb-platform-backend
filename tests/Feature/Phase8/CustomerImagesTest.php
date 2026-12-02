<?php

namespace Tests\Feature\Phase8;

use App\Services\Support\StoreSupportNotificationService;
use App\Tenancy\TenantConnectionManager;
use App\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\Phase8CustomerTestCase;
use Tests\Support\Phase8SupportSchema;

class CustomerImagesTest extends Phase8CustomerTestCase
{
    private string $imageRoot;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('platform.storefront_images_enabled', true);
        config()->set('platform.storefront_profile_enabled', true);
        config()->set('platform.storefront_support_enabled', true);
        $this->imageRoot = base_path('.phase8/private-images-'.Str::uuid());
        config()->set('tenant_operations.files_root', $this->imageRoot);
        $this->app->beforeResolving(StoreSupportNotificationService::class, fn () => throw new \LogicException('No external image notifications.'));
        foreach ($this->stores as $key => $store) {
            Phase8SupportSchema::create($this->anchors[$key]);
            $context = app(TenantContext::class);
            $context->activateOperation($store);
            app(TenantConnectionManager::class)->connect($context);
            try {
                (require base_path('database/migrations/2026_11_22_000004_create_online_store_customer_support_requests.php'))->up();
                $migration = require base_path('database/migrations/2026_11_23_000008_create_online_store_customer_images.php');
                $migration->up();
                $migration->down();
                $migration->up();
            } finally {
                DB::purge($context->connectionName());
                $context->clear();
                DB::setDefaultConnection('mysql');
            }
        }
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->imageRoot) && is_dir($this->imageRoot)) {
                $base = realpath(base_path('.phase8'));
                $target = realpath($this->imageRoot);
                if (! $base || ! $target || ! str_starts_with(strtolower(str_replace('\\', '/', $target)), strtolower(str_replace('\\', '/', $base)).'/private-images-') || is_link($target)) {
                    throw new \LogicException('Unsafe image fixture cleanup.');
                }
                File::deleteDirectory($target);
            }
        } finally {
            parent::tearDown();
        }
    }

    private function ready(string $shop = 'a'): string
    {
        $this->create($shop);

        return $this->login($shop);
    }

    private function upload(string $token, ?string $request = null, string $shop = 'a', ?int $conversation = null, ?UploadedFile $file = null, array $extra = [])
    {
        $this->flushHeaders();

        return $this->call('POST', '/api/platform/customer/stores/store-'.$shop.'/'.($conversation === null ? 'profile/avatar' : 'support/'.$conversation.'/images'),
            ['client_request_id' => $request ?? (string) Str::uuid(), ...$extra], [], ['image' => $file ?? UploadedFile::fake()->image('photo.png', 4, 4)],
            ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_STORE_ID' => $this->stores[$shop]->id, 'HTTP_AUTHORIZATION' => 'Bearer '.$token]);
    }

    private function content(string $token, string $id, string $shop = 'a')
    {
        $this->flushHeaders();

        return $this->get('/api/platform/customer/stores/store-'.$shop.'/images/'.$id, ['Accept' => 'application/json', 'X-Store-ID' => $this->stores[$shop]->id, 'Authorization' => 'Bearer '.$token]);
    }

    private function thread(string $token): int
    {
        return $this->callStore('a', 'support', ['context_type' => 'general', 'message' => 'Synthetic support', 'client_message_id' => (string) Str::uuid()], $token)->assertCreated()->json('conversation.id');
    }

    public function test_support_documents_audio_and_video_keep_owned_bytes_and_replay_identity(): void
    {
        $token = $this->ready();
        $thread = $this->thread($token);
        $this->ready('b');
        $wav = 'RIFF'.pack('V', 38).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, 8000, 16000, 2, 16).'data'.pack('V', 2)."\x00\x00";
        $mp4 = pack('N', 24).'ftypmp42'.pack('N', 0).'mp42isom';
        foreach ([['document.pdf', "%PDF-1.4\nPrivate\n%%EOF", 'document', 'application/pdf'], ['voice.wav', $wav, 'audio', 'audio/x-wav'], ['video.mp4', $mp4, 'video', 'video/mp4']] as [$name,$bytes,$type,$mime]) {
            $request = (string) Str::uuid();
            $file = fn () => UploadedFile::fake()->createWithContent($name, $bytes);
            $created = $this->upload($token, $request, conversation: $thread, file: $file());
            $this->assertSame(201, $created->getStatusCode(), $name.' '.$file()->getMimeType().' bytes='.strlen($bytes));
            $created->assertJsonPath('message.message_type', $type);
            $id = $created->json('message.images.0.id');
            $this->upload($token, $request, conversation: $thread, file: $file())->assertOk()->assertJsonPath('replayed', true);
            $response = $this->content($token, $id);
            $this->assertSame(200, $response->getStatusCode(), $name.' '.$created->json('message.images.0.mime'));
            $response->assertHeader('Content-Type', $created->json('message.images.0.mime'));
            $this->upload($token, conversation: null, file: $file())->assertUnprocessable();
            $other = $this->login('b');
            $this->content($other, $id, 'b')->assertNotFound();
        }
        $this->assertSame(3, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM online_store_customer_images')->fetchColumn());
    }

    public function test_avatar_is_private_replay_safe_and_bound_to_current_store_and_owner(): void
    {
        $token = $this->ready();
        $request = (string) Str::uuid();
        $created = $this->upload($token, $request)->assertCreated()->assertJsonPath('image.kind', 'avatar')->assertJsonPath('replayed', false);
        $id = $created->json('image.id');
        $this->assertSame($id, $created->json('user.avatar.id'));
        $this->upload($token, $request)->assertOk()->assertJsonPath('image.id', $id)->assertJsonPath('replayed', true);
        $this->content($token, $id)->assertOk()->assertHeader('X-Image-ID', $id)->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->callStore('a', 'me', [], $token)->assertOk()->assertJsonPath('user.avatar.id', $id)->assertJsonMissingPath('user.profile_image_path');
        $other = $this->ready('b');
        $this->upload($other, shop: 'b')->assertCreated();
        $this->content($other, $id, 'b')->assertNotFound();
        $this->callStore('a', 'register', $this->account(['email' => 'other@example.test']))->assertCreated();
        $second = $this->callStore('a', 'login', ['email' => 'other@example.test', 'password' => 'sample-password'])->assertOk()->json('token');
        $this->content($second, $id)->assertNotFound();
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM online_store_customer_images')->fetchColumn());
        $path = $this->anchors['a']->query('SELECT path FROM online_store_customer_images')->fetchColumn();
        $this->assertStringStartsWith('private/customer-images/1/', $path);
        $this->assertStringNotContainsString('storage/', $created->getContent());
    }

    public function test_support_image_uses_original_message_authority_without_broadcasts_or_legacy_public_paths(): void
    {
        $token = $this->ready();
        $thread = $this->thread($token);
        $request = (string) Str::uuid();
        $created = $this->upload($token, $request, conversation: $thread, extra: ['message' => 'Synthetic caption'])->assertCreated()->assertJsonPath('message.message_type', 'image')->assertJsonPath('message.body', 'Synthetic caption')->assertJsonCount(1, 'message.images');
        $id = $created->json('message.images.0.id');
        $this->upload($token, $request, conversation: $thread, extra: ['message' => 'Synthetic caption'])->assertOk()->assertJsonPath('message.id', $created->json('message.id'))->assertJsonPath('replayed', true);
        $this->upload($token, $request, conversation: $thread, extra: ['message' => 'Changed caption'])->assertStatus(409);
        $this->content($token, $id)->assertOk();
        $this->flushHeaders();
        $this->getJson('/api/platform/customer/stores/store-a/support/'.$thread, ['X-Store-ID' => $this->stores['a']->id, 'Authorization' => 'Bearer '.$token])->assertOk()->assertJsonPath('messages.1.images.0.id', $id);
        $this->assertSame(2, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM support_messages')->fetchColumn());
        $this->assertSame(2, (int) $this->anchors['a']->query('SELECT support_unread_count FROM support_conversations')->fetchColumn());
    }

    public function test_upload_rejects_wrong_content_dimensions_fields_and_unknown_or_closed_threads(): void
    {
        $token = $this->ready();
        $this->upload($token, file: UploadedFile::fake()->createWithContent('image.png', '<html>not an image</html>'))->assertUnprocessable();
        $this->upload($token, file: UploadedFile::fake()->image('wide.png', 4097, 1))->assertUnprocessable();
        $this->upload($token, extra: ['user_id' => 2])->assertForbidden();
        $this->upload($token, conversation: 999)->assertNotFound();
        $thread = $this->thread($token);
        $this->anchors['a']->exec("UPDATE support_conversations SET status='closed'");
        $this->upload($token, conversation: $thread)->assertStatus(409);
        $this->assertSame(0, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM online_store_customer_images')->fetchColumn());
    }

    public function test_storage_is_rolled_back_when_image_metadata_cannot_commit(): void
    {
        $token = $this->ready();
        $this->anchors['a']->exec("CREATE TRIGGER reject_image BEFORE INSERT ON online_store_customer_images BEGIN SELECT RAISE(ABORT,'synthetic image failure'); END");
        $this->upload($token)->assertStatus(500);
        $this->assertSame(0, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM online_store_customer_images')->fetchColumn());
        $this->assertNull($this->anchors['a']->query('SELECT profile_image_path FROM users WHERE id=1')->fetchColumn());
        $this->assertCount(0, is_dir($this->imageRoot) ? File::allFiles($this->imageRoot) : []);
    }

    public function test_old_avatar_replay_does_not_restore_it_or_accept_changed_bytes(): void
    {
        $token = $this->ready();
        $firstRequest = (string) Str::uuid();
        $first = $this->upload($token, $firstRequest)->assertCreated()->json('image.id');
        $second = $this->upload($token, file: UploadedFile::fake()->image('new.png', 5, 5))->assertCreated()->json('image.id');
        $this->upload($token, $firstRequest)->assertOk()->assertJsonPath('image.id', $first)->assertJsonPath('user.avatar.id', $second);
        $this->upload($token, $firstRequest, file: UploadedFile::fake()->image('changed.png', 6, 6))->assertStatus(409);
        $this->callStore('a', 'me', [], $token)->assertOk()->assertJsonPath('user.avatar.id', $second);
    }

    public function test_binary_is_rejected_after_corruption_or_an_unsafe_metadata_path(): void
    {
        $token = $this->ready();
        $id = $this->upload($token)->assertCreated()->json('image.id');
        $relative = $this->anchors['a']->query('SELECT path FROM online_store_customer_images')->fetchColumn();
        $path = $this->imageRoot.'/tenants/'.$this->stores['a']->id.'/'.$relative;
        file_put_contents($path, 'synthetic corruption');
        $this->content($token, $id)->assertNotFound();
        $this->anchors['a']->exec("UPDATE online_store_customer_images SET path='../outside.png'");
        $this->content($token, $id)->assertNotFound();
    }

    public function test_images_respect_flags_guests_thread_ownership_quotas_and_request_shape(): void
    {
        $token = $this->ready();
        $thread = $this->thread($token);
        $id = $this->upload($token, conversation: $thread)->assertCreated()->json('message.images.0.id');
        $this->anchors['a']->exec('UPDATE support_conversations SET requester_user_id=2');
        $this->content($token, $id)->assertNotFound();
        $this->upload($token, conversation: $thread)->assertNotFound();
        config()->set('platform.storefront_images_enabled', false);
        $this->upload($token)->assertStatus(503);
        $this->content($token, $id)->assertStatus(503);
        config()->set('platform.storefront_images_enabled', true);
        $this->upload('')->assertUnauthorized();
        $this->upload($token, extra: ['url' => 'https://foreign.example/file'])->assertUnprocessable();
        $this->upload($token, file: UploadedFile::fake()->image('large.png')->size(5121))->assertUnprocessable();
        for ($i = 0; $i < 9; $i++) {
            $this->upload($token)->assertCreated();
        }
        $this->upload($token)->assertStatus(429);
        $this->assertSame(10, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM online_store_customer_images')->fetchColumn());
        $this->flushHeaders();
        foreach ([[], ['image' => [UploadedFile::fake()->image('nested.png')]], ['image' => UploadedFile::fake()->image('a.png'), 'other' => UploadedFile::fake()->image('b.png')]] as $files) {
            $this->call('POST', '/api/platform/customer/stores/store-a/profile/avatar', ['client_request_id' => (string) Str::uuid()], [], $files, ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_STORE_ID' => $this->stores['a']->id, 'HTTP_AUTHORIZATION' => 'Bearer '.$token])->assertUnprocessable();
        }
    }

    public function test_first_support_image_is_atomic_replay_safe_and_uses_the_original_conversation_authority(): void
    {
        $token = $this->ready();
        $request = (string) Str::uuid();
        $send = function (array $extra = []) use ($token, $request) {
            $this->flushHeaders();

            return $this->call('POST', '/api/platform/customer/stores/store-a/support/images', ['client_request_id' => $request, 'message' => '', ...$extra], [], ['image' => UploadedFile::fake()->image('photo.png', 4, 4)], ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_STORE_ID' => $this->stores['a']->id, 'HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        };
        $created = $send()->assertCreated()->assertJsonPath('message.message_type', 'image')->assertJsonPath('message.body', null)->assertJsonCount(1, 'message.images');
        $send()->assertOk()->assertJsonPath('replayed', true)->assertJsonPath('conversation.id', $created->json('conversation.id'));
        $send(['message' => 'changed'])->assertStatus(409);
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM support_conversations')->fetchColumn());
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM support_messages')->fetchColumn());
        $this->callStore('a', 'support', ['context_type' => 'general', 'message' => 'changed text', 'client_message_id' => $request], $token)->assertStatus(409);
    }

    public function test_export_synthetic_image_contract_without_tokens_or_filesystem_paths(): void
    {
        $bundle = ['schema' => 1, 'synthetic' => true];
        foreach (['a', 'b'] as $shop) {
            $token = $this->ready($shop);
            $bundle[$shop]['bootstrap'] = $this->getStore($shop, 'bootstrap')->assertOk()->json();
            $bundle[$shop]['avatar'] = $this->upload($token, shop: $shop)->assertCreated()->json();
            $file = UploadedFile::fake()->image('photo.png', 4, 4);
            $bundle[$shop]['base64'] = base64_encode(file_get_contents($file->getRealPath()));
            $this->flushHeaders();
            $bundle[$shop]['support'] = $this->call('POST', '/api/platform/customer/stores/store-'.$shop.'/support/images', ['client_request_id' => (string) Str::uuid(), 'message' => 'Synthetic image caption'], [], ['image' => $file], ['HTTP_ACCEPT' => 'application/json', 'HTTP_X_STORE_ID' => $this->stores[$shop]->id, 'HTTP_AUTHORIZATION' => 'Bearer '.$token])->assertCreated()->json();
        }
        $json = json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
        $this->assertStringNotContainsString('rsc_', $json);
        $this->assertStringNotContainsString('private/customer-images', $json);
        if (getenv('RETAIL_PHASE8_IMAGES_EXPORT') === '1') {
            file_put_contents(base_path('.phase8/images-contract.json'),$json);
        }
    }
}
