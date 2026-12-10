<?php

namespace App\Tenancy\Runtime;

use App\Models\Platform\Store;
use App\Models\User;
use App\Services\Storefront\CustomerSessions;
use App\Tenancy\Operations\OperationFailed;
use Carbon\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

final class RecoveryDelivery
{
    public function deliver(Store $store, object $run, array $payload, bool $account = false): void
    {
        $settings = $account ? null : app(IntegrationConnections::class)->require($store->id, 'smtp');
        if (! $account && ! config('platform_runtime.external_delivery_enabled')) {
            throw new OperationFailed('external_delivery_disabled');
        }
        app(RuntimeScope::class)->run($store, function () use ($store, $payload, $settings, $account) {
            $db = DB::connection();
            $outbox = $db->table('online_store_customer_recovery_outbox')->where('id', $payload['outbox_id'])
                ->where('store_uuid', $store->id)->first();
            if (! $outbox) {
                throw new OperationFailed('recovery_outbox_unavailable');
            }
            if (in_array($outbox->status, ['sent', 'expired', 'verified', 'completed'], true)) {
                return;
            }
            if ($outbox->status !== 'pending') {
                throw new OperationFailed('recovery_delivery_unknown');
            }
            $challenge = $db->table('online_store_customer_recovery')->where('id', $outbox->challenge_id)->where('store_uuid', $store->id)->first();
            $user = $challenge ? User::find($challenge->user_id) : null;
            $expired = ! $challenge || Carbon::parse($outbox->expires_at)->isPast() || $challenge->used_at || $challenge->verified_at
                || ! app(CustomerSessions::class)->eligible($user)
                || ! hash_equals($challenge->credential_hash, hash('sha256', $user->password));
            if ($expired) {
                $db->table('online_store_customer_recovery_outbox')->where('id', $outbox->id)
                    ->update(['status' => 'expired', 'encrypted_payload' => null, 'updated_at' => now()]);

                return;
            }
            $material = json_decode(Crypt::decryptString($outbox->encrypted_payload), true, flags: JSON_THROW_ON_ERROR);
            $path = 's/'.$store->slug.'/account/recovery?store_id='.$store->id;
            if (($material['store_id'] ?? null) !== $store->id || ($material['recovery_path'] ?? null) !== $path
                || $material['to'] !== $user->email || ! preg_match('/^[0-9]{6}$/D', $material['otp'] ?? '')) {
                throw new OperationFailed('recovery_delivery_identity_changed');
            }
            $db->table('online_store_customer_recovery_outbox')->where('id', $outbox->id)->update(['status' => 'sending', 'updated_at' => now()]);
            try {
                $subject = $store->name.' — رمز استعادة الحساب';
                $body = 'رمز استعادة حسابك: '.$material['otp']."\n".rtrim(config('app.url'), '/').'/'.$path;
                if ($account) {
                    app(AccountMail::class)->send($material['to'], $subject, $body);
                } else {
                    app(ExternalDelivery::class)->mail($settings, $material['to'], $subject, $body);
                }
                $db->table('online_store_customer_recovery_outbox')->where('id', $outbox->id)
                    ->update(['status' => 'sent', 'encrypted_payload' => null, 'updated_at' => now()]);
            } catch (\Throwable) {
                // SMTP can accept a message before the connection fails. Never
                // send this OTP a second time without a fresh recovery request.
                $db->table('online_store_customer_recovery_outbox')->where('id', $outbox->id)
                    ->update(['status' => 'unknown', 'encrypted_payload' => null, 'updated_at' => now()]);
                throw new OperationFailed('recovery_delivery_unknown');
            }
        });
    }
}
