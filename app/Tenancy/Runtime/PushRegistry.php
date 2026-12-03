<?php

namespace App\Tenancy\Runtime;

use App\Models\Platform\Store;
use App\Models\Platform\StoreAccessToken;
use App\Models\Platform\StoreMembership;
use App\Models\User;
use App\Services\Platform\EmployeeAccountWorkspace;
use App\Services\Storefront\CustomerSessions;
use App\Tenancy\Operations\OperationFailed;
use App\Tenancy\StoreResolver;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PushRegistry
{
    public function register(string $storeId, string $actorKind, string $actorId, string $authBinding, array $data): string
    {
        if (! in_array($actorKind, ['customer', 'admin'], true) || ! Str::isUuid($data['installation_id'])
            || strlen($data['token']) < 20 || strlen($data['token']) > 4096
            || preg_match('/[\x00-\x20]/', $data['token'])) {
            throw new OperationFailed('invalid_push_registration');
        }
        $db = DB::connection('platform');
        $app = $db->table('platform_push_apps')->where([
            'environment' => config('platform_runtime.environment'), 'audience' => $actorKind,
            'application_id' => $data['application_id'], 'platform' => $data['platform'], 'enabled' => true,
        ])->first();
        if (! $app || ($actorKind === 'customer' ? $app->store_id !== $storeId : $app->store_id !== null)) {
            throw new OperationFailed('push_app_binding_required');
        }
        $settings = app(IntegrationConnections::class)->require($storeId, 'fcm');
        if ($settings['project_id'] !== $app->firebase_project_id) {
            throw new OperationFailed('push_project_mismatch');
        }
        $tokenHash = hash('sha256', $data['token']);

        return $db->transaction(function () use ($db, $app, $storeId, $actorKind, $actorId, $authBinding, $data, $tokenHash) {
            $tokens = $db->table('platform_push_devices');
            $key = ['app_id' => $app->id, 'store_id' => $storeId, 'installation_hash' => hash('sha256', $data['installation_id'])];
            $old = (clone $tokens)->where($key)->lockForUpdate()->first();
            $collision = (clone $tokens)->where('token_hash', $tokenHash)->lockForUpdate()->first();
            if ($collision && ($collision->app_id !== $app->id || $collision->actor_kind !== $actorKind
                || ($collision->actor_id !== $actorId && $collision->revoked_at === null)
                || $collision->installation_hash !== $key['installation_hash'])) {
                throw new OperationFailed('push_token_already_bound');
            }
            // Unified admin may bind one installation to several shops, but a
            // single token row is active in the selected shop at a time.
            if ($collision && $collision->store_id !== $storeId) {
                $tokens->where('id', $collision->id)->delete();
            }
            $id = $old?->id ?? (string) Str::uuid();
            $tokens->updateOrInsert($key, ['id' => $id, 'environment' => config('platform_runtime.environment'),
                'actor_kind' => $actorKind, 'actor_id' => $actorId, 'auth_binding' => $authBinding, 'token_hash' => $tokenHash,
                'encrypted_token' => Crypt::encryptString($data['token']), 'revoked_at' => null,
                'last_seen_at' => now(), 'created_at' => $old?->created_at ?? now(), 'updated_at' => now()]);

            return $id;
        });
    }

    public function revoke(string $storeId, string $actorKind, string $actorId, string $installation): void
    {
        DB::connection('platform')->table('platform_push_devices')->where([
            'store_id' => $storeId, 'actor_kind' => $actorKind, 'actor_id' => $actorId,
            'environment' => config('platform_runtime.environment'), 'installation_hash' => hash('sha256', $installation),
        ])->update(['revoked_at' => now(), 'updated_at' => now()]);
    }

    public function queueToken(string $storeId, string $token, string $title, string $body, array $data): string
    {
        $device = DB::connection('platform')->table('platform_push_devices')->where([
            'store_id' => $storeId, 'environment' => config('platform_runtime.environment'), 'token_hash' => hash('sha256', $token),
        ])->whereNull('revoked_at')->first();
        if (! $device) {
            throw new OperationFailed('push_registration_required');
        }
        $payload = $this->payload($device, $title, $body, $data);
        $run = app(TaskRuns::class)->create($storeId, 'runtime.push', (string) Str::uuid(), $payload);
        app(TaskRuns::class)->enqueue($run);

        return $run->id;
    }

    public function payload(object $device, string $title, string $body, array $data): array
    {
        return ['device_id' => $device->id, 'actor_id' => $device->actor_id, 'actor_kind' => $device->actor_kind,
            'app_id' => $device->app_id, 'token_hash' => $device->token_hash, 'auth_binding' => $device->auth_binding,
            'title' => mb_substr((string) ($data['notification_safe_title'] ?? $title), 0, 150),
            'body' => mb_substr((string) ($data['notification_safe_body'] ?? $body), 0, 1000), 'type' => mb_substr((string) ($data['type'] ?? 'update'), 0, 80),
            'presentation' => app(PushPresentation::class)->forDevice($device, (string) ($data['type'] ?? 'update'), $data)];
    }

    public function deliver(Store $store, object $run, array $payload): void
    {
        app(RuntimeScope::class)->run($store, function () use ($store, $run, $payload) {
            $db = DB::connection('platform');
            $device = $db->table('platform_push_devices')->where([
                'id' => $payload['device_id'], 'store_id' => $store->id, 'environment' => $run->environment,
                'actor_kind' => $payload['actor_kind'], 'actor_id' => $payload['actor_id'], 'app_id' => $payload['app_id'],
                'token_hash' => $payload['token_hash'],
                'auth_binding' => $payload['auth_binding'],
            ])->whereNull('revoked_at')->first();
            if (! $device) {
                throw new OperationFailed('push_actor_or_token_changed');
            }
            $app = $db->table('platform_push_apps')->where('id', $device->app_id)->where('environment', $run->environment)->where('enabled', true)->first();
            if (! $app || $app->audience !== $device->actor_kind || ($app->audience === 'customer' && $app->store_id !== $store->id)) {
                throw new OperationFailed('push_app_unavailable');
            }
            if ($device->actor_kind === 'customer') {
                $actor = User::find($device->actor_id);
                if (! app(CustomerSessions::class)->eligible($actor)) {
                    throw new OperationFailed('push_actor_unavailable');
                }
                $session = DB::table('online_store_customer_sessions')->where('store_uuid', $store->id)->where('user_id', $actor->id)
                    ->where('token_hash', $device->auth_binding)->where('expires_at', '>', now())->first();
                if (! $session || ! hash_equals($session->credential_hash, hash('sha256', $actor->password))) {
                    throw new OperationFailed('push_session_unavailable');
                }
            } else {
                $token = StoreAccessToken::find($device->auth_binding);
                if (! $token || $token->store_id !== $store->id || $token->platform_user_id !== $device->actor_id) {
                    throw new OperationFailed('push_session_unavailable');
                }
                app(StoreResolver::class)->fromToken($token);
                $member = StoreMembership::where('store_id', $store->id)->where('platform_user_id', $device->actor_id)->where('status', 'active')->first();
                if (! $member) {
                    throw new OperationFailed('push_membership_unavailable');
                }
                app(StoreResolver::class)->requireMembership($member);
                $actor = User::find($member->tenant_user_id);
                if (! $actor || $actor->is_blocked || ! in_array($actor->type, ['admin', 'employee'], true)
                    || ($actor->type === 'employee' && (! $actor->employee || $actor->employee->is_suspended))) {
                    throw new OperationFailed('push_actor_unavailable');
                }
                if ($actor->type === 'employee' && EmployeeAccountWorkspace::pending((int) $actor->id)) {
                    throw new OperationFailed('push_identity_sync_pending');
                }
            }
            $settings = app(IntegrationConnections::class)->require($store->id, 'fcm');
            if ($settings['project_id'] !== $app->firebase_project_id) {
                throw new OperationFailed('push_project_mismatch');
            }
            app(ExternalDelivery::class)->push($settings, Crypt::decryptString($device->encrypted_token), [
                'store_id' => $store->id, 'environment' => $run->environment, 'application_id' => $app->application_id,
                'actor_kind' => $device->actor_kind, 'actor_id' => $device->actor_id,
                'auth_binding' => $device->auth_binding,
                'event_id' => $run->id, 'type' => $payload['type'], 'title' => $payload['title'], 'body' => $payload['body'],
            ] + array_intersect_key($payload['presentation'] ?? [], array_flip(['notification_channel_id', 'notification_android_sound',
                'notification_priority', 'notification_vibration', 'notification_foreground_banner', 'notification_lock_screen'])));
        });
    }
}
