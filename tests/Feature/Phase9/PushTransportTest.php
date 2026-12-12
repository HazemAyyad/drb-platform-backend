<?php

namespace Tests\Feature\Phase9;

use App\Tenancy\Runtime\ExternalDelivery;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Messaging\CloudMessage;
use Tests\Support\Phase9RuntimeTestCase;

class PushTransportTest extends Phase9RuntimeTestCase
{
    public function test_installed_firebase_sdk_builds_a_data_only_token_message_before_transport(): void
    {
        config()->set('platform_runtime.external_delivery_enabled', true);
        $messaging = \Mockery::mock(Messaging::class);
        $payload = ['store_id' => $this->stores['a']->id, 'title' => 'Synthetic SDK check', 'body' => 'No real delivery'];
        $messaging->shouldReceive('send')->once()->withArgs(function (CloudMessage $message) use ($payload) {
            $wire = $message->jsonSerialize();
            $this->assertSame('synthetic-device-token', $wire['token']);
            $this->assertSame($payload, $wire['data']);
            $this->assertArrayNotHasKey('notification', $wire);
            $this->assertArrayNotHasKey('topic', $wire);
            $this->assertSame('high', $wire['android']['priority']);
            $this->assertSame('300s', $wire['android']['ttl']);
            $this->assertSame('background', $wire['apns']['headers']['apns-push-type']);
            $this->assertSame('5', $wire['apns']['headers']['apns-priority']);
            $this->assertSame(1, $wire['apns']['payload']['aps']['content-available']);

            return true;
        })->andReturn(['name' => 'synthetic-only']);
        $delivery = new class($messaging) extends ExternalDelivery
        {
            public function __construct(private Messaging $client) {}

            protected function messaging(array $config): Messaging
            {
                return $this->client;
            }
        };
        $delivery->push([], 'synthetic-device-token', $payload);
    }
}
