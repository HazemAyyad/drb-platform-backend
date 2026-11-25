<?php

namespace Tests\Feature\Phase9;

use App\Support\ShiplySettings;
use App\Tenancy\Operations\OperationFailed;
use App\Tenancy\Runtime\IntegrationConnections;
use App\Tenancy\Runtime\RealtimeChannels;
use App\Tenancy\Runtime\RuntimeScope;
use App\Tenancy\Runtime\TaskRuns;
use App\Tenancy\TenantAccessDenied;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\Phase9RuntimeTestCase;

class SharedProvidersTest extends Phase9RuntimeTestCase
{
    private function pusher(string $key = 'a'): void
    {
        app(IntegrationConnections::class)->save($this->stores[$key]->id, 'pusher', [
            'app_id' => '123', 'key' => 'shared-public-key', 'secret' => 'synthetic-secret', 'cluster' => 'eu',
        ], true);
    }

    public function test_shared_pusher_app_still_has_different_store_actor_session_and_environment_channels(): void
    {
        $this->pusher('a');
        $this->pusher('b');
        $channels = app(RealtimeChannels::class);
        $a = $channels->descriptor($this->stores['a']->id, 'customer', '1', 'session-a');
        $b = $channels->descriptor($this->stores['b']->id, 'customer', '1', 'session-a');
        $this->assertSame($a['key'], $b['key']);
        $this->assertNotSame($a['channel'], $b['channel']);
        $this->assertNotSame($a['channel'], $channels->descriptor($this->stores['a']->id, 'admin', '1', 'session-a')['channel']);
        $this->assertNotSame($a['channel'], $channels->descriptor($this->stores['a']->id, 'customer', '1', 'new-session')['channel']);
        $auth = $channels->authorize($this->stores['a']->id, 'customer', '1', 'session-a', $a['channel'], '1.2');
        $this->assertSame('shared-public-key:'.hash_hmac('sha256', '1.2:'.$a['channel'], 'synthetic-secret'), $auth['auth']);
        $this->assertStringNotContainsString('synthetic-secret', json_encode($a));
        try {
            $channels->authorize($this->stores['b']->id, 'customer', '1', 'session-a', $a['channel'], '1.2');
            $this->fail();
        } catch (TenantAccessDenied $error) {
            $this->assertSame('realtime_channel_forbidden', $error->getResponse()->getData(true)['code']);
        }
        config()->set('platform_runtime.environment', 'production');
        $this->expectException(OperationFailed::class);
        $channels->descriptor($this->stores['a']->id, 'customer', '1', 'session-a');
    }

    public function test_customer_realtime_auth_uses_current_session_and_rejects_cross_store_channels_and_logout(): void
    {
        $this->create();
        $token = $this->login();
        $this->pusher();
        $this->pusher('b');
        $headers = ['Authorization' => 'Bearer '.$token, 'X-Store-ID' => $this->stores['a']->id];
        $this->flushHeaders();
        $descriptor = $this->getJson('/api/platform/customer/stores/store-a/realtime', $headers)->assertOk()->json('realtime');
        $this->postJson('/api/platform/customer/stores/store-a/realtime/auth', [
            'channel_name' => $descriptor['channel'], 'socket_id' => '123.456',
        ], $headers)->assertOk()->assertJsonStructure(['auth']);
        $this->postJson('/api/platform/customer/stores/store-a/realtime/auth', [
            'channel_name' => str_replace($this->stores['a']->id, $this->stores['b']->id, $descriptor['channel']), 'socket_id' => '123.456',
        ], $headers)->assertForbidden();
        $this->callStore('a', 'logout', [], $token)->assertOk();
        $this->flushHeaders();
        $this->getJson('/api/platform/customer/stores/store-a/realtime', $headers)->assertUnauthorized();
    }

    public function test_shiply_credentials_belong_to_store_and_are_shared_by_its_customer_and_admin_context_only(): void
    {
        config()->set('shiply.api_keys.test', 'forbidden-global-key');
        $connections = app(IntegrationConnections::class);
        foreach (['a', 'b'] as $key) {
            $connections->save($this->stores[$key]->id, 'shiply', [
                'api_key' => 'merchant-'.$key, 'webhook_secret' => 'synthetic-hook-'.$key, 'mode' => 'test',
            ], true);
        }
        foreach (['a', 'b'] as $key) {
            app(RuntimeScope::class)->run($this->stores[$key], function () use ($key) {
                $this->assertSame('merchant-'.$key, ShiplySettings::apiKey());
                $this->assertTrue(ShiplySettings::isEnabled());
                try {
                    ShiplySettings::apiKey('live');
                    $this->fail();
                } catch (OperationFailed $error) {
                    $this->assertSame('shiply_mode_mismatch', $error->getMessage());
                }
                try {
                    ShiplySettings::webhookUrl();
                    $this->fail();
                } catch (OperationFailed $error) {
                    $this->assertSame('shiply_platform_webhook_not_ready', $error->getMessage());
                }
            });
        }
        $this->expectException(OperationFailed::class);
        ShiplySettings::apiKey();
    }

    public function test_one_corrupt_store_setting_does_not_stop_other_stores_and_foreign_environment_cannot_enqueue(): void
    {
        DB::connection('platform')->table('platform_runtime_stores')->where('store_id', $this->stores['a']->id)->update(['tasks' => '["unknown-task"]']);
        $counts = app(TaskRuns::class)->dispatchDue(CarbonImmutable::parse('2026-11-24T10:00:00Z'));
        $this->assertSame(1, $counts['failed_stores']);
        $this->assertSame(1, $counts['queued']);
        $run = app(TaskRuns::class)->create($this->stores['b']->id, 'runtime.health', 'environment-test');
        config()->set('platform_runtime.environment', 'production');
        $this->expectException(OperationFailed::class);
        app(TaskRuns::class)->enqueue($run);
    }
}
