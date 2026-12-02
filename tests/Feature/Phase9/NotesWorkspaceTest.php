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

class NotesWorkspaceTest extends Phase8StorefrontTestCase
{
    private string $mediaRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mediaRoot = 'F:/retail-platform-build-cache/notes-media-tests/'.Str::uuid();
        config()->set('tenant_operations.files_root', $this->mediaRoot);
        foreach ($this->stores as $key => $store) {
            EmployeeWorkspaceSchema::create($this->anchors[$key]);
            app(TenantExecution::class)->run($store, function () {
                (require database_path('migrations/2026_11_29_000002_create_employee_operation_requests_table.php'))->up();
                (require database_path('migrations/2026_11_29_000003_create_employee_push_outbox_table.php'))->up();
                User::forceCreate(['id' => 1, 'name' => 'Synthetic owner', 'email' => 'owner@example.test', 'type' => 'admin', 'password' => 'unused']);
                DB::table('customers')->insert(['id' => 1, 'name' => 'Synthetic customer']);
                DB::table('boxes')->insert(['id' => 1, 'name' => 'Synthetic till', 'currency' => 'شيكل', 'total' => 1000, 'is_shown' => true]);
            });
        }
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->mediaRoot) && is_dir($this->mediaRoot)) {
                $path = str_replace('\\', '/', realpath($this->mediaRoot));
                if (! preg_match('~^F:/retail-platform-build-cache/notes-media-tests/[a-f0-9-]{36}$~D', $path) || is_link($this->mediaRoot)) {
                    throw new \LogicException('Unsafe contact fixture cleanup.');
                }
                File::deleteDirectory($path);
            }
        } finally {
            parent::tearDown();
        }
    }

    private function operation(string $path, array $body = [], ?string $key = null, string $method = 'POST')
    {
        $this->flushHeaders();

        return $this->json($method, '/api/'.$path, $body, ['Authorization' => 'Bearer '.$this->tokens['a'],
            'X-Store-ID' => $this->stores['a']->id, 'X-Operation-ID' => $key ?? (string) Str::uuid()]);
    }

    public function test_private_note_sharing_edit_permissions_and_attachment_deletion_stay_in_shop(): void
    {
        app(TenantExecution::class)->run($this->stores['a'], function () {
            User::forceCreate(['id' => 2, 'name' => 'Synthetic colleague', 'email' => 'colleague@example.test', 'type' => 'admin', 'password' => 'unused']);
            User::forceCreate(['id' => 3, 'name' => 'Synthetic outsider', 'email' => 'outsider@example.test', 'type' => 'admin', 'password' => 'unused']);
        });
        $key = (string) Str::uuid();
        $body = ['title' => 'Synthetic private note', 'body_json' => [['insert' => 'Private note text']], 'visibility' => 'private'];
        $note = $this->operation('notes', $body, $key)->assertCreated()->assertJsonPath('status', 'success')->json('note.id');
        $this->operation('notes', $body, $key)->assertCreated()->assertJsonPath('note.id', $note);
        $this->assertSame(1, (int) $this->anchors['a']->query('SELECT COUNT(*) FROM notes')->fetchColumn());
        $this->flushHeaders();
        $attachment = $this->call('POST', '/api/notes/'.$note.'/attachments', [], [], ['file' => UploadedFile::fake()->createWithContent('private.pdf', "%PDF-1.4\nSynthetic private note file\n%%EOF")],
            ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$this->tokens['a'], 'HTTP_X_STORE_ID' => $this->stores['a']->id, 'HTTP_X_OPERATION_ID' => (string) Str::uuid()])->assertCreated();
        $url = $attachment->json('attachment.url');
        $this->assertStringContainsString('/platform-media/'.$this->stores['a']->id.'/', $url);
        $this->flushHeaders();
        $this->get($url, ['Accept' => 'application/json'])->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->operation('notes/'.$note.'/sharing', ['collaborators' => [['user_id' => 2, 'permission' => 'view']]])->assertOk();
        $this->operation('notes/'.$note.'/attachments/'.$attachment->json('attachment.id'), [], null, 'DELETE')->assertOk();
        $this->operation('notes/'.$note, [], '', 'GET')->assertJsonCount(0, 'note.attachments');
        $this->flushHeaders();
        $this->get($url, ['Accept' => 'application/json'])->assertNotFound();
        $this->assertSame(0, (int) $this->anchors['b']->query('SELECT COUNT(*) FROM notes')->fetchColumn());
        $this->memberships['a']->update(['tenant_user_id' => 2]);
        $this->tokens['a'] = app(StoreTokenIssuer::class)->issue($this->owner, $this->memberships['a']);
        $this->operation('notes/'.$note, [], '', 'GET')->assertOk()->assertJsonPath('note.can_edit', false);
        $this->operation('notes/'.$note, ['title' => 'Forbidden'], null, 'PUT')->assertForbidden();
        $this->operation('notes/'.$note, [], null, 'DELETE')->assertForbidden();
        $this->memberships['a']->update(['tenant_user_id' => 3]);
        $this->tokens['a'] = app(StoreTokenIssuer::class)->issue($this->owner, $this->memberships['a']);
        $this->operation('notes/'.$note,[],'','GET')->assertForbidden();
    }
}
