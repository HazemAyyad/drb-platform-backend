<?php

namespace Tests\Feature\Phase8;

use App\Models\Platform\PlatformUser;
use App\Models\Platform\StoreAppEvent;
use App\Models\Platform\StoreAppRequest;
use App\Services\Platform\StoreAppRequests;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use LogicException;
use Tests\Support\Phase8MemoryTestCase;

class StoreAppRequestTest extends Phase8MemoryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config()->set('platform.store_app_requests_enabled', true);
        if ((new \ReflectionMethod($this, $this->name()))->getDeclaringClass()->getName() === self::class) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.18.'.random_int(0, 250).'.'.random_int(1, 250)]);
        }
    }

    private function body(array $replace = []): array
    {
        return array_replace(['expected_version' => 0, 'submit' => false, 'name' => 'متجر تجريبي',
            'description' => 'وصف محل الاختبار', 'languages' => ['ar'], 'support_email' => 'support@example.test',
            'privacy_url' => 'https://example.test/privacy', 'support_url' => 'https://example.test/support'], $replace);
    }

    private function login(): string
    {
        return $this->postJson('/api/platform/auth/login', ['email' => $this->owner->email,
            'password' => 'disposable-password'])->assertOk()->json('platform_token');
    }

    private function reviewer(): PlatformUser
    {
        return PlatformUser::create(['name' => 'Reviewer', 'email' => 'reviewer@example.test',
            'password' => 'disposable-password', 'status' => 'active', 'is_super_admin' => true]);
    }

    public function test_owner_draft_submission_and_version_conflicts_are_central_only(): void
    {
        $token = $this->login();
        $url = '/api/platform/stores/'.$this->stores['a']->id.'/app-request';
        $this->queries = [];
        $this->withToken($token)->getJson($url)->assertOk()->assertJsonPath('app_request', null);
        $this->withToken($token)->putJson($url, $this->body())->assertOk()->assertJsonPath('app_request.version', 1);
        $this->withToken($token)->putJson($url, $this->body())->assertStatus(409);
        $this->withToken($token)->putJson($url, $this->body(['expected_version' => 1, 'submit' => true]))
            ->assertOk()->assertJsonPath('app_request.status', 'submitted');
        $this->withToken($token)->putJson($url, $this->body(['expected_version' => 2]))->assertStatus(409);
        $this->assertSame(1, StoreAppRequest::count());
        $this->assertSame(2, StoreAppEvent::count());
        foreach ($this->queries as $query) {
            $this->assertSame('platform', $query['connection']);
        }
    }

    public function test_manager_revoked_member_and_tenant_token_cannot_submit(): void
    {
        $this->memberships['b']->update(['role' => 'manager']);
        $token = $this->login();
        $url = '/api/platform/stores/'.$this->stores['b']->id.'/app-request';
        $this->withToken($token)->putJson($url, $this->body())->assertForbidden();
        $this->withToken($token)->getJson($url)->assertForbidden();
        $this->memberships['a']->delete();
        $this->withToken($token)->getJson('/api/platform/stores/'.$this->stores['a']->id.'/app-request')->assertForbidden();
        $this->withToken($this->tokens['b'])->putJson($url, $this->body())->assertUnauthorized();
        $this->assertSame(0, StoreAppRequest::count());
    }

    public function test_request_validates_urls_and_does_not_mass_assign_ids_or_status(): void
    {
        $token = $this->login();
        $url = '/api/platform/stores/'.$this->stores['a']->id.'/app-request';
        $this->withToken($token)->putJson($url, $this->body(['privacy_url' => 'http://insecure.test']))->assertUnprocessable();
        $this->withToken($token)->putJson($url, $this->body(['languages' => ['ar', 'ar']]))->assertUnprocessable();
        $this->withToken($token)->putJson($url, $this->body(['status' => 'published', 'android_id' => 'com.attacker.app']))
            ->assertOk()->assertJsonPath('app_request.status', 'draft')->assertJsonPath('app_request.android_id', null);
    }

    public function test_review_web_interface_is_super_admin_only_and_keeps_event_history(): void
    {
        $row = app(StoreAppRequests::class)->save($this->owner, $this->stores['a']->id, $this->body(['submit' => true]));
        $this->get('/platform/store-app-request')->assertOk()->assertSee('طلب تطبيق متجر');
        $this->get('/platform/store-apps')->assertRedirect('/platform/login');
        $this->actingAs($this->owner, 'platform')->get('/platform/store-apps')->assertForbidden();
        $admin = PlatformUser::create(['name' => 'Reviewer', 'email' => 'reviewer@example.test',
            'password' => 'disposable-password', 'status' => 'active', 'is_super_admin' => true]);
        $this->actingAs($admin, 'platform')->get('/platform/store-apps')->assertOk()->assertSee('متجر تجريبي');
        $this->actingAs($admin, 'platform')->get('/platform/store-apps/'.$row->id)->assertOk()->assertSee('معرف Android');
        $this->post('/platform/store-apps/'.$row->id, ['expected_version' => 1, 'status' => 'approved',
            'android_id' => 'com.example.storea', 'ios_id' => 'com.example.storea'])->assertRedirect();
        $service = app(StoreAppRequests::class);
        $service->review($admin, $row->id, ['expected_version' => 2, 'status' => 'building']);
        $service->review($admin, $row->id, ['expected_version' => 3, 'status' => 'build_failed', 'note' => 'Synthetic failure']);
        $service->review($admin, $row->id, ['expected_version' => 4, 'status' => 'building']);
        $this->assertSame(5, StoreAppEvent::where('request_id', $row->id)->count());
        $this->assertSame('com.example.storea', $row->fresh()->android_id);
    }

    public function test_failed_audit_rolls_back_request_and_event(): void
    {
        Event::listen('eloquent.creating: App\Models\Platform\PlatformAuditLog', function ($audit): void {
            if (str_starts_with($audit->action, 'store_app.')) {
                throw new \RuntimeException('Synthetic audit failure');
            }
        });
        $this->withToken($this->login())->putJson('/api/platform/stores/'.$this->stores['a']->id.'/app-request', $this->body())->assertStatus(500);
        $this->assertSame(0, StoreAppRequest::count());
        $this->assertSame(0, StoreAppEvent::count());
    }

    public function test_owner_cannot_review_or_skip_publication_states(): void
    {
        $row = app(StoreAppRequests::class)->save($this->owner, $this->stores['a']->id, $this->body(['submit' => true]));
        $this->expectException(TenantAccessDenied::class);
        app(StoreAppRequests::class)->review($this->owner, $row->id, ['expected_version' => 1, 'status' => 'published']);
    }

    public function test_web_form_tracks_a_release_without_uploading_and_rejects_old_builds(): void
    {
        $row = app(StoreAppRequests::class)->save($this->owner, $this->stores['a']->id, $this->body(['submit' => true]));
        $this->actingAs($this->reviewer(), 'platform');
        $url = '/platform/store-apps/'.$row->id;
        $this->post($url, ['expected_version' => '1', 'status' => 'approved',
            'android_id' => 'com.example.storea', 'ios_id' => 'com.example.storea'])->assertRedirect();
        $this->post($url, ['expected_version' => '1', 'status' => 'building'])->assertStatus(409);
        $this->post($url, ['expected_version' => '2', 'status' => 'building'])->assertRedirect();
        $this->post($url, ['expected_version' => '3', 'status' => 'ready_for_review'])->assertSessionHasErrors('artifact_sha256');
        $artifact = ['artifact_sha256' => str_repeat('a', 64), 'source_commit' => str_repeat('b', 40),
            'app_version' => '0.1.0', 'build_number' => '1'];
        $this->post($url, $artifact + ['expected_version' => '3', 'status' => 'ready_for_review'])->assertRedirect();
        $this->assertSame(1, $row->fresh()->latest_build_number);
        $this->post($url, ['expected_version' => '4', 'status' => 'submitted_to_store'])->assertRedirect();
        $this->post($url, ['expected_version' => '5', 'status' => 'published'])->assertSessionHasErrors('store_url');
        $this->post($url, ['expected_version' => '5', 'status' => 'published',
            'store_url' => 'https://example.test/store-a'])->assertRedirect();
        $this->post($url, ['expected_version' => '6', 'status' => 'building'])->assertRedirect();
        $this->post($url, $artifact + ['expected_version' => '7', 'status' => 'ready_for_review'])->assertSessionHasErrors('build_number');
        $artifact['build_number'] = '2';
        $this->post($url, $artifact + ['expected_version' => '7', 'status' => 'ready_for_review'])->assertRedirect();
        $this->assertSame(8, $row->fresh()->version);
        $this->assertSame(2, $row->fresh()->latest_build_number);
        $this->assertSame(8, StoreAppEvent::where('request_id', $row->id)->count());
        $this->get($url)->assertOk()->assertSee('صفحة')->assertSee(str_repeat('a', 64));
    }

    public function test_two_store_requests_keep_distinct_immutable_app_identifiers(): void
    {
        $service = app(StoreAppRequests::class);
        $a = $service->save($this->owner, $this->stores['a']->id, $this->body(['submit' => true]));
        $b = $service->save($this->owner, $this->stores['b']->id, $this->body(['submit' => true]));
        $this->actingAs($this->reviewer(), 'platform');
        $ids = ['android_id' => 'com.example.storea', 'ios_id' => 'com.example.storea'];
        $this->post('/platform/store-apps/'.$a->id, $ids + ['expected_version' => '1', 'status' => 'approved'])->assertRedirect();
        $this->post('/platform/store-apps/'.$b->id, $ids + ['expected_version' => '1', 'status' => 'approved'])->assertSessionHasErrors('android_id');
        $ids = ['android_id' => 'com.example.storeb', 'ios_id' => 'com.example.storeb'];
        $this->post('/platform/store-apps/'.$b->id, $ids + ['expected_version' => '1', 'status' => 'approved'])->assertRedirect();
        $this->post('/platform/store-apps/'.$b->id, ['expected_version' => '2', 'status' => 'needs_changes', 'note' => 'Update description'])->assertRedirect();
        $service->save($this->owner, $this->stores['b']->id, $this->body(['expected_version' => 3, 'submit' => true]));
        $this->post('/platform/store-apps/'.$b->id, ['expected_version' => '4', 'status' => 'approved',
            'android_id' => 'com.changed.storeb', 'ios_id' => 'com.changed.storeb'])->assertSessionHasErrors('android_id');
        $this->assertSame('com.example.storeb', $b->fresh()->android_id);
        $this->assertSame('submitted', $b->fresh()->status);
        $this->assertSame('com.example.storea', $a->fresh()->android_id);
    }

    public function test_review_audit_failure_rolls_back_version_identifiers_and_events(): void
    {
        $row = app(StoreAppRequests::class)->save($this->owner, $this->stores['a']->id, $this->body(['submit' => true]));
        $this->actingAs($this->reviewer(), 'platform');
        Event::listen('eloquent.creating: App\Models\Platform\PlatformAuditLog', function ($audit): void {
            if ($audit->action === 'store_app.approved') {
                throw new \RuntimeException('Synthetic review audit failure');
            }
        });
        $this->post('/platform/store-apps/'.$row->id, ['expected_version' => '1', 'status' => 'approved',
            'android_id' => 'com.example.storea', 'ios_id' => 'com.example.storea'])->assertStatus(500);
        $this->assertSame('submitted', $row->fresh()->status);
        $this->assertSame(1, $row->fresh()->version);
        $this->assertNull($row->fresh()->android_id);
        $this->assertSame(1, StoreAppEvent::where('request_id', $row->id)->count());
    }

    public function test_feature_switch_closes_api_and_owner_ui_without_querying_app_tables(): void
    {
        $token = $this->login();
        config()->set('platform.store_app_requests_enabled', false);
        $this->queries = [];
        $this->withToken($token)->getJson('/api/platform/stores/'.$this->stores['a']->id.'/app-request')->assertStatus(503);
        $this->get('/platform/store-app-request')->assertOk()->assertSee('غير متاحة حاليًا')->assertDontSee('id="login"', false);
        foreach ($this->queries as $query) {
            $this->assertStringNotContainsString('store_app_', $query['sql']);
        }
    }

    public function test_connection_is_memory_only_and_operational_access_is_blocked_before_connecting(): void
    {
        $central = DB::connection('platform');
        $this->assertSame('sqlite', $central->getPdo()->getAttribute(\PDO::ATTR_DRIVER_NAME));
        foreach ($central->getPdo()->query('PRAGMA database_list')->fetchAll(\PDO::FETCH_ASSOC) as $database) {
            $this->assertSame('', $database['file'], 'The fixture must not use an on-disk SQLite database.');
        }
        $this->assertSame(['platform'], array_keys(DB::getConnections()));
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Operational database access requires the matching tenant context.');
        DB::connection('mysql');
    }
}
