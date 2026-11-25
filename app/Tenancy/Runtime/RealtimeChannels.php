<?php

namespace App\Tenancy\Runtime;

use App\Tenancy\Operations\OperationFailed;
use App\Tenancy\TenantAccessDenied;
use Pusher\Pusher;

/** The existing Doctor Bike Channels App can be reused without legacy channels. */
final class RealtimeChannels
{
    public function descriptor(string $storeId, string $kind, string $actorId, string $binding): array
    {
        app(TaskRuns::class)->configured();
        if (! in_array($kind, ['customer', 'admin'], true) || $actorId === '' || $binding === '') {
            throw new OperationFailed('realtime_actor_required');
        }
        $settings = app(IntegrationConnections::class)->require($storeId, 'pusher');

        return ['key' => $settings['key'], 'cluster' => $settings['cluster'],
            'channel' => 'private-rp-v1-'.config('platform_runtime.environment').'-'.$storeId.'-'.$kind.'-'.substr(hash('sha256', $actorId.'|'.$binding), 0, 32)];
    }

    public function authorize(string $storeId, string $kind, string $actorId, string $binding, string $channel, string $socket): array
    {
        $expected = $this->descriptor($storeId, $kind, $actorId, $binding);
        if (! hash_equals($expected['channel'], $channel) || ! preg_match('/^[0-9]{1,20}\.[0-9]{1,20}$/D', $socket)) {
            throw new TenantAccessDenied('realtime_channel_forbidden', 403);
        }
        $settings = app(IntegrationConnections::class)->require($storeId, 'pusher');

        // authorizeChannel is a local HMAC; no provider request or message send.
        return json_decode((new Pusher($settings['key'], $settings['secret'], $settings['app_id'],
            ['cluster' => $settings['cluster'], 'useTLS' => true]))->authorizeChannel($channel, $socket), true, flags: JSON_THROW_ON_ERROR);
    }
}
