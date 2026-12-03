<?php

namespace App\Services\Platform;

use App\Models\NotificationSound;
use App\Tenancy\Operations\TenantFiles;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

final class NotificationWorkspace
{
    public static function definition(Request $request): ?bool
    {
        $route = $request->method().' '.$request->path();
        $id = '[1-9][0-9]{0,17}';
        $type = '[a-z][a-z0-9_]{0,99}';
        if (preg_match("~^GET api/admin/(?:notification-(?:catalog|policies|templates|sounds|sounds-manifest|devices|deliveries|audience-options|employee-options|audits)|notification-sounds/$id/file)$~D", $route)) return false;
        if (preg_match("~^(?:PUT api/admin/notification-(?:policies|templates)/$type|POST api/admin/notification-policies/$type/reset|POST api/admin/notification-sounds|(?:PUT|DELETE) api/admin/notification-sounds/$id|POST api/admin/notification-device-sounds/sync|POST api/admin/notifications/manual-employees|POST api/admin/notification-deliveries/$id/retry|POST api/admin/notifications/$id/(?:delivery-event|retry))$~D", $route)) return true;

        return null;
    }

    public function authorize(Request $request): void
    {
        if (self::definition($request) === null || $request->user()?->type !== 'admin') throw new TenantAccessDenied('notification_management_required');
    }

    public static function upload(Request $request): bool
    {
        return $request->method().' '.$request->path() === 'POST api/admin/notification-sounds';
    }

    public function store(UploadedFile $file): string
    {
        $mime = mime_content_type($file->getRealPath());
        $extension = ['audio/wav' => 'wav', 'audio/x-wav' => 'wav', 'audio/vnd.wave' => 'wav', 'audio/mpeg' => 'mp3', 'audio/mp3' => 'mp3', 'audio/x-caf' => 'caf', 'audio/caf' => 'caf'][$mime] ?? null;
        abort_unless($extension && $file->getSize() <= 2097152, 422);
        $relative = 'NotificationSounds/'.hash_file('sha256', $file->getRealPath()).'.'.$extension;
        $target = app(TenantFiles::class)->path($relative);
        if (!is_dir(dirname($target))) mkdir(dirname($target), 0700, true);
        if (!is_file($target)) {
            $temporary = $target.'.'.bin2hex(random_bytes(8));
            try {
                if (!copy($file->getRealPath(), $temporary) || !rename($temporary, $target)) throw new \RuntimeException('sound_copy_failed');
                chmod($target, 0600);
            } finally { if (is_file($temporary) && !is_link($temporary)) unlink($temporary); }
        }
        $this->path($relative);

        return $relative;
    }

    public function path(string $relative): string
    {
        abort_unless(preg_match('~^NotificationSounds/([a-f0-9]{64})\.(wav|mp3|caf)$~D', $relative, $parts), 404);
        $path = app(TenantFiles::class)->path($relative);
        abort_unless(is_file($path) && !is_link($path) && filesize($path) <= 2097152 && hash_equals($parts[1], hash_file('sha256', $path)), 404);

        return $path;
    }

    public function file(NotificationSound $sound)
    {
        abort_unless($sound->source === 'uploaded' && $sound->is_active, 404);
        return response()->file($this->path((string) $sound->getRawOriginal('file_path')), [
            'Content-Type' => $sound->mime_type ?: 'application/octet-stream', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ])->setPrivate();
    }

    public function devices()
    {
        $members = \App\Models\Platform\StoreMembership::where('store_id', app(\App\Tenancy\TenantContext::class)->store()->id)
            ->where('status', 'active')->get()->keyBy('platform_user_id');
        $devices = \Illuminate\Support\Facades\DB::connection('platform')->table('platform_push_devices')->where([
            'store_id' => app(\App\Tenancy\TenantContext::class)->store()->id, 'environment' => config('platform_runtime.environment'), 'actor_kind' => 'admin',
        ])->whereNull('revoked_at')->get()->map(function ($device) use ($members) {
            $member = $members->get($device->actor_id);
            $user = $member ? \App\Models\User::find($member->tenant_user_id) : null;
            $metadata = $user ? \App\Models\AdminDeviceToken::where('user_id', $user->id)->withCount([
                'sounds as ready_sounds_count' => fn ($q) => $q->where('status', 'ready'),
                'sounds as failed_sounds_count' => fn ($q) => $q->where('status', 'failed'),
            ])->get()->first(fn ($row) => hash_equals($device->token_hash, hash('sha256', $row->fcm_token))) : null;
            return ['id' => $device->id, 'user_id' => $user?->id, 'user' => $user?->only(['id', 'name', 'email']),
                'device_name' => 'DRB', 'last_seen_at' => $device->last_seen_at, 'ready_sounds_count' => $metadata?->ready_sounds_count ?? 0, 'failed_sounds_count' => $metadata?->failed_sounds_count ?? 0];
        })->filter(fn ($device) => $device['user_id'] !== null)->values();

        return response()->json(['status' => 'success', 'devices' => $devices]);
    }

    public function soundDevice(Request $request, string $token): \App\Models\AdminDeviceToken
    {
        $context = app(\App\Tenancy\TenantContext::class);
        $valid = \Illuminate\Support\Facades\DB::connection('platform')->table('platform_push_devices')->where([
            'store_id' => $context->store()->id, 'environment' => config('platform_runtime.environment'), 'actor_kind' => 'admin',
            'actor_id' => $context->token()->platform_user_id, 'auth_binding' => $context->token()->id, 'token_hash' => hash('sha256', $token),
        ])->whereNull('revoked_at')->exists();
        abort_unless($valid, 404);

        return \App\Models\AdminDeviceToken::updateOrCreate(['user_id' => $request->user()->id, 'fcm_token' => $token], ['device_name' => 'DRB', 'last_seen_at' => now()]);
    }

    public function validateSoundReport(array $row): void
    {
        if ($row['status'] !== 'ready') return;
        $context = app(\App\Tenancy\TenantContext::class);
        $environment = substr(hash('sha256', rtrim(config('app.url'), '/').'/'), 0, 20);
        $scope = substr(hash('sha256', $environment.'|'.$context->store()->id.'|'.$context->token()->platform_user_id), 0, 20);
        $expected = 'dr_bike_custom_'.$scope.'_'.$row['sound_id'].'_v'.$row['version'];
        $sound = NotificationSound::findOrFail($row['sound_id']);
        abort_unless($sound->source === 'uploaded' && $sound->is_active && (int) $sound->version === (int) $row['version']
            && is_string($row['channel_id'] ?? null) && hash_equals($expected, $row['channel_id']), 422);
    }
}
