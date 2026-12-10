<?php

namespace App\Tenancy\Runtime;

use App\Models\Platform\Store;
use App\Models\Platform\StoreMembership;
use App\Models\User;
use App\Tenancy\Operations\OperationFailed;
use App\Tenancy\Operations\StoreOperationLock;
use App\Tenancy\TenantContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Mail is journaled with the tenant transaction; SMTP runs after commit only. */
final class NotificationMailOutbox
{
    public function user(User $user, string $subject, string $body, string $category = 'notification'): string
    {
        if (config('platform.mode') !== 'platform' || ! Schema::hasTable('platform_mail_outbox')) {
            app(NotificationRunGuard::class)->failed();
            throw new OperationFailed('mail_outbox_required');
        }
        $store = app(TenantContext::class)->store();
        if (! filter_var($user->email, FILTER_VALIDATE_EMAIL)) {
            throw new OperationFailed('mail_recipient_unavailable');
        }
        $id = (string) Str::uuid();
        DB::table('platform_mail_outbox')->insert(['id' => $id, 'store_id' => $store->id, 'environment' => config('platform_runtime.environment'),
            'encrypted_payload' => Crypt::encryptString(json_encode(['user_id' => (int) $user->id, 'to' => $user->email, 'subject' => $subject, 'body' => $body], JSON_THROW_ON_ERROR)),
            'status' => 'pending', 'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now()]
            + ($category === 'account' ? ['category' => 'account'] : []));

        return $id;
    }

    public function dispatch(Store $store): int
    {
        if (! config('platform_runtime.external_delivery_enabled')) {
            return 0;
        }
        try {
            app(IntegrationConnections::class)->require($store->id, 'smtp');
        } catch (OperationFailed) {
            return 0;
        }

        return app(StoreOperationLock::class)->run($store->id, function () use ($store) {
            $ids = app(RuntimeScope::class)->run($store, fn ($db) => $db->getSchemaBuilder()->hasTable('platform_mail_outbox') ? $db->table('platform_mail_outbox')
                ->when($db->getSchemaBuilder()->hasColumn('platform_mail_outbox', 'category'), fn ($query) => $query->where('category', 'notification'))
                ->where('store_id', $store->id)->where('environment', config('platform_runtime.environment'))->where('status', 'pending')->whereNull('dispatched_at')->where('expires_at', '>', now())->orderBy('id')->limit(100)->pluck('id')->all() : []);
            $count = 0;
            foreach ($ids as $id) {
                $run = app(TaskRuns::class)->create($store->id, 'runtime.notification-mail', 'mail:'.$id, ['outbox_id' => $id]);
                if ($run->status === 'queued' && $run->dispatched_at === null) {
                    app(TaskRuns::class)->enqueue($run);
                    $count++;
                }
                app(RuntimeScope::class)->run($store, fn ($db) => $db->table('platform_mail_outbox')->where('id', $id)->where('store_id', $store->id)->update(['dispatched_at' => now(), 'updated_at' => now()]));
            }

            return $count;
        });
    }

    public function deliver(Store $store, array $payload, bool $account = false): void
    {
        $smtp = $account ? null : app(IntegrationConnections::class)->require($store->id, 'smtp');
        if (! $account && ! config('platform_runtime.external_delivery_enabled')) {
            throw new OperationFailed('external_delivery_disabled');
        }
        app(RuntimeScope::class)->run($store, function ($db) use ($store, $payload, $smtp, $account) {
            $query = $db->table('platform_mail_outbox')->where('id', $payload['outbox_id'] ?? '')->where('store_id', $store->id)->where('environment', config('platform_runtime.environment'));
            if ($account || $db->getSchemaBuilder()->hasColumn('platform_mail_outbox', 'category')) {
                $query->where('category', $account ? 'account' : 'notification');
            }
            $row = (clone $query)->first();
            if (! $row) {
                throw new OperationFailed('mail_outbox_unavailable');
            }
            if (in_array($row->status, ['sent', 'expired', 'cancelled'], true)) {
                return;
            }
            if ($row->status !== 'pending') {
                throw new OperationFailed('mail_delivery_unknown');
            }
            if (Carbon::parse($row->expires_at)->isPast()) {
                $query->update(['status' => 'expired', 'encrypted_payload' => null, 'finished_at' => now(), 'updated_at' => now()]);

                return;
            }
            $material = json_decode(Crypt::decryptString($row->encrypted_payload), true, flags: JSON_THROW_ON_ERROR);
            $user = User::find($material['user_id']);
            $types = $account ? ['User', 'employee'] : ['admin', 'employee'];
            if (! $user || $user->is_blocked || ! in_array($user->type, $types, true) || $user->email !== $material['to'] || $user->type === 'employee' && (! $user->employee || $user->employee->is_suspended)) {
                $query->update(['status' => 'cancelled', 'encrypted_payload' => null, 'finished_at' => now(), 'updated_at' => now()]);

                return;
            }
            if ($account && $user->type === 'employee' && ! StoreMembership::where('store_id', $store->id)
                ->where('tenant_user_id', $user->id)->where('status', 'active')
                ->whereHas('user', fn ($query) => $query->where('email', strtolower($user->email))->where('status', 'active'))->exists()) {
                return;
            }
            // Commit this state before calling SMTP. A dropped acknowledgement never resends.
            $query->update(['status' => 'sending', 'updated_at' => now()]);
            try {
                $subject = $store->name.' — '.$material['subject'];
                if ($account) {
                    app(AccountMail::class)->send($material['to'], $subject, $material['body']);
                } else {
                    app(ExternalDelivery::class)->mail($smtp, $material['to'], $subject, $material['body']);
                }
            } catch (\Throwable) {
                $query->update(['status' => 'unknown', 'encrypted_payload' => null, 'finished_at' => now(), 'updated_at' => now()]);
                throw new OperationFailed('mail_delivery_unknown');
            }
            $query->update(['status' => 'sent', 'encrypted_payload' => null, 'finished_at' => now(), 'updated_at' => now()]);
        });
    }
}
