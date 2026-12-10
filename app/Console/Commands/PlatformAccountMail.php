<?php

namespace App\Console\Commands;

use App\Models\Platform\Store;
use App\Models\Platform\StoreInvitation;
use App\Models\Platform\PlatformUser;
use App\Services\Platform\AccountRecovery;
use App\Services\Platform\OrganizationRegistration;
use App\Services\Platform\StoreIdentity;
use App\Tenancy\Operations\StoreOperationLock;
use App\Tenancy\Runtime\AccountMail;
use App\Tenancy\Runtime\NotificationMailOutbox;
use App\Tenancy\Runtime\RecoveryDelivery;
use App\Tenancy\Runtime\RuntimeScope;
use App\Tenancy\StoreResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class PlatformAccountMail extends Command
{
    protected $signature = 'platform:account-mail';

    protected $description = 'Send queued account recovery and welcome mail only';

    public function handle(AccountMail $mailer, AccountRecovery $recovery): int
    {
        if (! $mailer->ready()) {
            $this->line('account_mail_unavailable');

            return self::SUCCESS;
        }
        $lock = Cache::store('file')->lock('platform-account-mail', 120);
        if (! $lock->get()) {
            return self::SUCCESS;
        }
        try {
            $deadline = microtime(true) + 40;
            $this->process($mailer, $recovery, $deadline);
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }

    private function process(AccountMail $mailer, AccountRecovery $recovery, float $deadline): void
    {
        $central = DB::connection('platform')->table('platform_account_recoveries');
        (clone $central)->where('status', 'pending')->where('expires_at', '<=', now())
            ->update(['status' => 'expired', 'encrypted_code' => null, 'updated_at' => now()]);
        $counts = ['sent' => 0, 'processed' => 0, 'errors' => 0];
        if (filled(config('platform_account_mail.organization_signup_plan_code'))) {
            $registrations = app(OrganizationRegistration::class);
            foreach ($registrations->pending() as $id) {
                if (microtime(true) >= $deadline - 20) {
                    break;
                }
                try {
                    $status = $registrations->deliver($id, $mailer);
                    $counts['sent'] += (int) ($status === 'sent');
                    $counts['errors'] += (int) ($status === 'unknown');
                } catch (\Throwable $error) {
                    $counts['errors']++;
                    Log::warning('platform.organization_registration_mail_failed', ['exception_type' => class_basename($error)]);
                }
            }
        }
        foreach ((clone $central)->where('status', 'pending')->orderBy('created_at')->limit(10)->pluck('platform_user_id') as $userId) {
            if (microtime(true) >= $deadline) {
                break;
            }
            try {
                $status = $recovery->deliver($userId, $mailer);
                $counts['sent'] += (int) ($status === 'sent');
                $counts['errors'] += (int) ($status === 'unknown');
            } catch (\Throwable $error) {
                $counts['errors']++;
                Log::warning('platform.account_recovery_mail_failed', ['exception_type' => class_basename($error)]);
            }
        }
        $this->sendInvitations($mailer, $deadline, $counts);

        // Resume with the next store on the next tick if the worker reaches its time budget.
        $cache = Cache::store('file');
        $cursor = $cache->get('platform-account-mail-store-cursor');
        $stores = Store::where('status', 'active')
            ->when($cursor, fn ($query) => $query->where('id', '>', $cursor))->lazyById();
        $finished = true;
        foreach ($stores as $store) {
            if (microtime(true) >= $deadline) {
                $finished = false;
                break;
            }
            try {
                app(StoreResolver::class)->requireStore($store);
                app(StoreOperationLock::class)->run($store->id, function () use ($store, $deadline, &$counts): void {
                    $this->sendStoreMail($store, $deadline, $counts);
                });
            } catch (\Throwable $error) {
                $counts['errors']++;
                Log::warning('platform.store_account_mail_failed', ['store_id' => $store->id, 'exception_type' => class_basename($error)]);
            }
            $cache->put('platform-account-mail-store-cursor', $store->id, 3600);
        }
        if ($finished) {
            $cache->forget('platform-account-mail-store-cursor');
        }
        $this->line(json_encode($counts, JSON_THROW_ON_ERROR));
    }

    private function sendInvitations(AccountMail $mailer, float $deadline, array &$counts): void
    {
        $queued = StoreInvitation::whereNotNull('encrypted_mail_token');
        (clone $queued)->where('expires_at', '<=', now())->update(['encrypted_mail_token' => null]);
        $invitations = $queued->where('status', 'pending')->where('expires_at', '>', now())->oldest()->limit(8)->get(['id', 'store_id']);
        foreach ($invitations as $selected) {
            if (microtime(true) >= $deadline - 10) {
                return;
            }
            try {
                $sent = app(StoreOperationLock::class)->run($selected->store_id, function () use ($mailer, $selected): bool {
                    $invite = StoreInvitation::findOrFail($selected->id);
                    if (! $invite->encrypted_mail_token || $invite->status !== 'pending' || $invite->expires_at->isPast()) {
                        return false;
                    }
                    try {
                        $store = app(StoreIdentity::class)->member(PlatformUser::findOrFail($invite->invited_by), $invite->store_id, true)->store;
                    } catch (\App\Tenancy\TenantAccessDenied) {
                        $invite->update(['encrypted_mail_token' => null]);

                        return false;
                    }
                    $code = $invite->id.'.'.Crypt::decryptString($invite->encrypted_mail_token);
                    $invite->update(['encrypted_mail_token' => null]);
                    $link = rtrim(config('app.url'), '/').'/platform/store-invitation#'.$code;
                    $mailer->send($invite->email, 'دعوة للانضمام إلى '.$store->name,
                        "افتح الرابط لقبول دعوتك إلى المحل.\n{$link}\nالدعوة صالحة لمدة 48 ساعة.");

                    return true;
                });
                $counts['sent'] += (int) $sent;
            } catch (\Throwable $error) {
                $counts['errors']++;
                Log::warning('platform.store_invitation_mail_failed', ['exception_type' => class_basename($error)]);
            }
        }
    }

    private function sendStoreMail(Store $store, float $deadline, array &$counts): void
    {
        $work = app(RuntimeScope::class)->run($store, function ($db) use ($store): array {
            $items = [];
            $schema = $db->getSchemaBuilder();
            if ($schema->hasTable('online_store_customer_recovery_outbox')) {
                $query = $db->table('online_store_customer_recovery_outbox')->where('store_uuid', $store->id)->where('status', 'pending');
                (clone $query)->where('expires_at', '<=', now())->update(['status' => 'expired', 'encrypted_payload' => null, 'updated_at' => now()]);
                $items['recovery'] = $query->orderBy('id')->limit(10)->pluck('id');
            }
            if ($schema->hasColumn('platform_mail_outbox', 'category')) {
                $query = $db->table('platform_mail_outbox')->where('store_id', $store->id)
                    ->where('environment', config('platform_runtime.environment'))->where('category', 'account')->where('status', 'pending');
                (clone $query)->where('expires_at', '<=', now())->update([
                    'status' => 'expired', 'encrypted_payload' => null, 'finished_at' => now(), 'updated_at' => now(),
                ]);
                $items['account'] = $query->orderBy('created_at')->limit(10)->pluck('id');
            }

            return $items;
        });
        foreach ($work as $kind => $ids) {
            foreach ($ids as $id) {
                if (microtime(true) >= $deadline) {
                    return;
                }
                try {
                    if ($kind === 'recovery') {
                        app(RecoveryDelivery::class)->deliver($store, (object) [], ['outbox_id' => $id], account: true);
                    } else {
                        app(NotificationMailOutbox::class)->deliver($store, ['outbox_id' => $id], account: true);
                    }
                    $counts['processed']++;
                } catch (\Throwable $error) {
                    $counts['errors']++;
                    Log::warning('platform.account_mail_item_failed', ['store_id' => $store->id, 'exception_type' => class_basename($error)]);
                }
            }
        }
    }
}
