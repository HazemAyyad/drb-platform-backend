<?php

namespace Tests\Feature\Phase9;

use App\Services\FirebaseService;
use App\Tenancy\Operations\OperationFailed;
use App\Tenancy\Runtime\ExternalDelivery;
use App\Tenancy\Runtime\PlatformFirebaseService;
use App\Tenancy\Runtime\PushRegistry;
use App\Tenancy\Runtime\TaskRuns;
use Illuminate\Support\Facades\DB;
use Tests\Support\Phase9RuntimeTestCase;

class PushRegistryTest extends Phase9RuntimeTestCase
{
    public function test_unified_admin_endpoint_binds_current_shop_and_revokes_on_membership_change(): void
    {
        foreach ($this->anchors as $db) {
            $db->exec("INSERT INTO users(id,name,email,password,type,is_blocked) VALUES(1,'Owner','owner@example.test','unused','admin',0)");
        }
        $this->firebase();
        $this->pushApp('a', 'admin');
        $data = $this->device('a', ['application_id' => 'com.example.admin']);
        $headers = ['Authorization' => 'Bearer '.$this->tokens['a'], 'X-Store-ID' => $this->stores['a']->id];
        $this->flushHeaders();
        $id = $this->postJson('/api/platform-devices', $data, $headers)->assertOk()->json('device_id');
        $row = DB::connection('platform')->table('platform_push_devices')->where('id', $id)->first();
        $this->assertSame($this->owner->id, $row->actor_id);
        $this->assertSame(substr($this->tokens['a'], 4, 36), $row->auth_binding);
        $this->flushHeaders();
        $this->postJson('/api/platform-devices', array_replace($data, ['application_id' => 'com.not.registered']), $headers)
            ->assertStatus(409)->assertJsonPath('code', 'push_registration_unavailable');
        $transport = \Mockery::mock(ExternalDelivery::class);
        $transport->shouldNotReceive('push');
        $this->app->instance(ExternalDelivery::class, $transport);
        $run = app(PushRegistry::class)->queueToken($this->stores['a']->id, $data['token'], 'Synthetic', 'Not sent', []);
        $this->memberships['a']->forceFill(['status' => 'suspended'])->save();
        app(TaskRuns::class)->execute($this->stores['a']->id, $run);
        $this->assertSame('blocked', DB::connection('platform')->table('platform_task_runs')->where('id', $run)->value('status'));
        $this->flushHeaders();
        $this->postJson('/api/platform-devices', $data, $headers)->assertUnauthorized();
    }

    public function test_device_endpoint_rejects_foreign_admin_header_and_runtime_off(): void
    {
        foreach ($this->anchors as $db) {
            $db->exec("INSERT INTO users(id,name,email,password,type,is_blocked) VALUES(1,'Owner','owner@example.test','unused','admin',0)");
        }
        $this->flushHeaders();
        $this->postJson('/api/platform-devices', $this->device(), [
            'Authorization' => 'Bearer '.$this->tokens['a'], 'X-Store-ID' => $this->stores['b']->id,
        ])->assertForbidden();
        config()->set('platform_runtime.enabled', false);
        $this->flushHeaders();
        $this->postJson('/api/platform-devices', $this->device(), [
            'Authorization' => 'Bearer '.$this->tokens['a'], 'X-Store-ID' => $this->stores['a']->id,
        ])->assertStatus(503);
    }

    private function readyDevice(string $key = 'a'): array
    {
        $this->create($key);
        $token = $this->login($key);
        $this->firebase($key);
        $this->pushApp($key);
        $data = $this->device($key);
        $id = app(PushRegistry::class)->register($this->stores[$key]->id, 'customer', '1', hash('sha256', $token), $data);

        return [$token, $data, $id];
    }

    public function test_customer_endpoint_binds_to_authenticated_shop_and_installed_application(): void
    {
        [$token, $data, $id] = $this->readyDevice();
        $this->flushHeaders();
        $this->postJson('/api/platform/customer/stores/store-a/devices', $data,
            ['Authorization' => 'Bearer '.$token, 'X-Store-ID' => $this->stores['a']->id])->assertOk()->assertJsonPath('device_id', $id);
        $this->flushHeaders();
        $this->postJson('/api/platform/customer/stores/store-b/devices', $data,
            ['Authorization' => 'Bearer '.$token, 'X-Store-ID' => $this->stores['b']->id])->assertUnauthorized();
        $row = DB::connection('platform')->table('platform_push_devices')->where('id', $id)->first();
        $this->assertStringNotContainsString($data['token'], $row->encrypted_token);
        $this->assertSame(hash('sha256', $token), $row->auth_binding);
    }

    public function test_wrong_app_or_project_or_foreign_token_cannot_be_bound(): void
    {
        [$token, $data] = $this->readyDevice();
        $this->firebase('b');
        $this->pushApp('b');
        try {
            app(PushRegistry::class)->register($this->stores['b']->id, 'customer', '1', hash('sha256', $token), $data);
            $this->fail();
        } catch (OperationFailed $error) {
            $this->assertSame('push_app_binding_required', $error->getMessage());
        }
        try {
            app(PushRegistry::class)->register($this->stores['b']->id, 'customer', '1', hash('sha256', $token), array_replace($data, ['application_id' => 'com.example.b']));
            $this->fail();
        } catch (OperationFailed $error) {
            $this->assertSame('push_token_already_bound', $error->getMessage());
        }
        DB::connection('platform')->table('platform_push_apps')->where('application_id', 'com.example.a')->update(['firebase_project_id' => 'other-project']);
        $this->expectException(OperationFailed::class);
        app(PushRegistry::class)->register($this->stores['a']->id, 'customer', '1', hash('sha256', $token), $data);
    }

    public function test_unknown_customer_application_is_a_controlled_http_denial(): void
    {
        [$token, $data] = $this->readyDevice();
        $data['application_id'] = 'com.not.registered';
        $this->flushHeaders();
        $this->postJson('/api/platform/customer/stores/store-a/devices', $data,
            ['Authorization' => 'Bearer '.$token, 'X-Store-ID' => $this->stores['a']->id])->assertStatus(409)
            ->assertJsonPath('code', 'push_registration_unavailable');
    }

    public function test_valid_delivery_uses_only_registered_token_and_explicit_project(): void
    {
        [$token, $data] = $this->readyDevice();
        $transport = \Mockery::mock(ExternalDelivery::class);
        $transport->shouldReceive('push')->once()->withArgs(function ($settings, $actual, $message) use ($data) {
            $this->assertSame('project-a-testing', $settings['project_id']);
            $this->assertSame($data['token'], $actual);
            $this->assertSame($this->stores['a']->id, $message['store_id']);
            $this->assertSame('com.example.a', $message['application_id']);
            $this->assertSame('1', $message['actor_id']);
            $this->assertSame('testing', $message['environment']);

            return true;
        });
        $this->app->instance(ExternalDelivery::class, $transport);
        $id = app(PushRegistry::class)->queueToken($this->stores['a']->id, $data['token'], 'Synthetic title', 'Synthetic body', []);
        app(TaskRuns::class)->execute($this->stores['a']->id, $id);
        app(TaskRuns::class)->execute($this->stores['a']->id, $id);
        $this->assertSame('succeeded', DB::connection('platform')->table('platform_task_runs')->where('id', $id)->value('status'));
    }

    public function test_logout_after_enqueue_prevents_delivery(): void
    {
        [$token, $data] = $this->readyDevice();
        $transport = \Mockery::mock(ExternalDelivery::class);
        $transport->shouldNotReceive('push');
        $this->app->instance(ExternalDelivery::class, $transport);
        $id = app(PushRegistry::class)->queueToken($this->stores['a']->id, $data['token'], 'Synthetic', 'Not sent', []);
        $this->callStore('a', 'logout', [], $token)->assertOk();
        app(TaskRuns::class)->execute($this->stores['a']->id, $id);
        $this->assertSame('push_session_unavailable', DB::connection('platform')->table('platform_task_runs')->where('id', $id)->value('error_code'));
    }

    public function test_token_rotation_and_explicit_revocation_invalidate_older_pending_payloads(): void
    {
        [$token, $data] = $this->readyDevice();
        $transport = \Mockery::mock(ExternalDelivery::class);
        $transport->shouldNotReceive('push');
        $this->app->instance(ExternalDelivery::class, $transport);
        $id = app(PushRegistry::class)->queueToken($this->stores['a']->id, $data['token'], 'Synthetic', 'Not sent', []);
        $data['token'] .= '-rotated';
        app(PushRegistry::class)->register($this->stores['a']->id, 'customer', '1', hash('sha256', $token), $data);
        app(TaskRuns::class)->execute($this->stores['a']->id, $id);
        $this->assertSame('blocked', DB::connection('platform')->table('platform_task_runs')->where('id', $id)->value('status'));
        $id = app(PushRegistry::class)->queueToken($this->stores['a']->id, $data['token'], 'Synthetic', 'Not sent', []);
        app(PushRegistry::class)->revoke($this->stores['a']->id, 'customer', '1', $data['installation_id']);
        app(TaskRuns::class)->execute($this->stores['a']->id, $id);
        $this->assertSame('blocked', DB::connection('platform')->table('platform_task_runs')->where('id', $id)->value('status'));
    }

    public function test_firebase_legacy_sender_never_loads_old_credentials_or_sends_without_registered_context(): void
    {
        $service = app(FirebaseService::class);
        $this->assertInstanceOf(PlatformFirebaseService::class, $service);
        $this->assertNull($service->messaging());
        $this->expectException(OperationFailed::class);
        $service->sendNotification('unregistered-fake-token', 'Test', 'Not sent');
    }
}
