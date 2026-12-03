<?php

namespace App\Tenancy\Runtime;

use App\Models\AdminDeviceToken;
use App\Models\Platform\StoreMembership;
use App\Services\NotificationControlService;
use App\Support\NotificationCatalog;
use Illuminate\Support\Facades\Schema;

/** Presentation only; never carries arbitrary sound URLs, paths or tokens. */
final class PushPresentation
{
    public function forDevice(object $device, string $type, array $event): array
    {
        if ($device->actor_kind !== 'admin' || !app(\App\Tenancy\TenantContext::class)->active() || !Schema::hasTable('notification_policies')) return [];
        $member = StoreMembership::where('store_id', $device->store_id)->where('platform_user_id', $device->actor_id)->where('status', 'active')->first();
        if (!$member) return [];
        $metadata = AdminDeviceToken::where('user_id', $member->tenant_user_id)->get()
            ->first(fn ($row) => hash_equals($device->token_hash, hash('sha256', $row->fcm_token)));
        $metadata ??= new AdminDeviceToken(['user_id' => $member->tenant_user_id]);
        $data = app(NotificationControlService::class)->deliveryData($type, $metadata);
        if ($type === 'employee_manual_message') $data = array_intersect_key($event, array_flip([
            'notification_channel_id', 'notification_android_sound', 'notification_priority', 'notification_vibration', 'notification_foreground_banner',
        ]));
        $channel = $data['notification_channel_id'] ?? '';
        if (str_starts_with($channel, 'dr_bike_custom_')) {
            $ready = $metadata->exists ? $metadata->sounds()->where('status', 'ready')
                ->where('notification_sound_id', $data['notification_sound_id'] ?? 0)->where('sound_version', $data['notification_sound_version'] ?? 1)->first() : null;
            if ($ready && preg_match('/^dr_bike_custom_[a-f0-9]{20}_[1-9][0-9]*_v[1-9][0-9]*(?:_no_vibration)?$/D', $ready->channel_id)) {
                $data['notification_channel_id'] = $ready->channel_id.(($data['notification_vibration'] ?? '1') === '0' ? '_no_vibration' : '');
            } else {
                // Legacy custom channels are not usable in the new package.
                unset($data['notification_channel_id'], $data['notification_android_sound']);
            }
        }
        $allowed = [];
        foreach (NotificationCatalog::bundledSounds() as $sound) {
            $allowed[$sound['channel']] = $sound['android'];
            $allowed[$sound['channel'].'_no_vibration'] = $sound['android'];
        }
        $channel = $data['notification_channel_id'] ?? '';
        if (array_key_exists($channel, $allowed)) $data['notification_android_sound'] = $allowed[$channel] ?? 'default';
        elseif (!str_starts_with($channel, 'dr_bike_custom_')) unset($data['notification_channel_id'], $data['notification_android_sound']);

        return array_map('strval', array_intersect_key($data, array_flip(['notification_channel_id', 'notification_android_sound',
            'notification_priority', 'notification_vibration', 'notification_foreground_banner', 'notification_lock_screen'])));
    }
}
