<?php

namespace App\Services\Storefront;

use App\Models\Platform\Store;
use App\Models\User;
use App\Services\OnlineStore\OnlineStoreAuditService;
use Carbon\Carbon;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/** Dedicated tenant-local recovery. No legacy broker, mail send or admin token. */
final class CustomerRecovery
{
    public const TTL = 15;

    private const DUMMY_HASH = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi';

    public static function proofMatches(string $proof, string $store): bool
    {
        return preg_match('/^rsr_([0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})\.[0-9a-f]{64}$/D', $proof, $match) && hash_equals($store, $match[1]);
    }

    public function request(Store $store, string $email, string $ip): array
    {
        $response = ['accepted' => true, 'retry_after' => 60];
        if (! $this->limit($store, $email, $ip, 'request', 3, 10)) {
            return $response;
        }
        // Pay the hash cost before lookup for eligible and missing identities.
        $otp = (string) random_int(100000, 999999);
        $otpHash = Hash::make($otp);
        $user = $this->user($email);
        if (! app(CustomerSessions::class)->eligible($user)) {
            return $response;
        }
        $this->invalidate($store, (int) $user->id);
        $expires = now()->addMinutes(self::TTL);
        $id = DB::table('online_store_customer_recovery')->insertGetId(['store_uuid' => $store->id, 'user_id' => $user->id,
            'identity_hash' => $this->identity($store, $email), 'credential_hash' => hash('sha256', $user->password),
            'otp_hash' => $otpHash, 'expires_at' => $expires, 'created_at' => now(), 'updated_at' => now()]);
        // Phase 9 supplies an explicitly configured sender. This transaction only
        // prepares encrypted, expiring delivery material; no external side effects.
        DB::table('online_store_customer_recovery_outbox')->insert(['store_uuid' => $store->id, 'challenge_id' => $id,
            'encrypted_payload' => Crypt::encryptString(json_encode(['to' => $user->email, 'otp' => $otp, 'store_id' => $store->id,
                'recovery_path' => 's/'.$store->slug.'/account/recovery?store_id='.$store->id], JSON_THROW_ON_ERROR)),
            'status' => 'pending', 'expires_at' => $expires, 'created_at' => now(), 'updated_at' => now()]);
        $this->audit($user, $id, 'requested');

        return $response;
    }

    public function verify(Store $store, string $email, string $otp, string $requestId, string $ip): array
    {
        if (! $this->limit($store, $email, $ip, 'verify', 5, 30)) {
            $this->invalid();
        }
        $row = DB::table('online_store_customer_recovery')->where('store_uuid', $store->id)->where('identity_hash', $this->identity($store, $email))
            ->whereNull('used_at')->orderByDesc('id')->lockForUpdate()->first();
        $correct = Hash::check($otp, $row?->otp_hash ?? self::DUMMY_HASH);
        $user = $row ? $this->user($email) : null;
        if (! $correct || ! $row || now()->gte(Carbon::parse($row->expires_at)) || ! $this->validUser($user, $row)) {
            $this->invalid();
        }
        if ($row->verified_at) {
            if ($row->verify_request_id !== $requestId || ! $row->encrypted_proof || now()->gte(Carbon::parse($row->proof_expires_at))) {
                $this->invalid();
            }

            return ['reset_proof' => Crypt::decryptString($row->encrypted_proof), 'expires_at' => Carbon::parse($row->proof_expires_at)->toIso8601String(), 'replayed' => true];
        }
        $proof = 'rsr_'.$store->id.'.'.bin2hex(random_bytes(32));
        $expires = now()->addMinutes(self::TTL);
        DB::table('online_store_customer_recovery')->where('id', $row->id)->update(['verified_at' => now(), 'proof_hash' => hash('sha256', $proof), 'proof_expires_at' => $expires,
            'verify_request_id' => $requestId, 'encrypted_proof' => Crypt::encryptString($proof), 'updated_at' => now()]);
        $this->clearDelivery($store, [$row->id], 'verified');
        $this->audit($user, (int) $row->id, 'verified');

        return ['reset_proof' => $proof, 'expires_at' => $expires->toIso8601String(), 'replayed' => false];
    }

    public function reset(Store $store, array $data, string $ip): array
    {
        if (! $this->limit($store, $ip, $ip, 'reset', 30, 30)) {
            $this->invalid();
        }
        $proof = $data['reset_proof'];
        if (! self::proofMatches($proof, $store->id)) {
            $this->invalid();
        }
        $row = DB::table('online_store_customer_recovery')->where('store_uuid', $store->id)->where('proof_hash', hash('sha256', $proof))->lockForUpdate()->first();
        if (! $row) {
            $this->invalid();
        }
        $user = User::lockForUpdate()->find($row->user_id);
        if (! app(CustomerSessions::class)->eligible($user) || $this->identity($store, mb_strtolower($user->email)) !== $row->identity_hash) {
            $this->invalid();
        }
        if ($row->used_at) {
            if ($row->reset_request_id !== $data['client_request_id'] || ! $row->completed_credential_hash ||
                ! hash_equals($row->completed_credential_hash, hash('sha256', $user->password)) || ! Hash::check($data['password'], $user->password)) {
                $this->invalid();
            }

            return ['password_reset' => true, 'replayed' => true];
        }
        if (! $row->verified_at || ! $row->proof_expires_at || now()->gte(Carbon::parse($row->proof_expires_at)) || ! $this->validUser($user, $row)) {
            $this->invalid();
        }
        $user->forceFill(['password' => Hash::make($data['password']), 'remember_token' => null])->save();
        DB::table('online_store_customer_recovery')->where('id', $row->id)->update(['used_at' => now(), 'reset_request_id' => $data['client_request_id'],
            'completed_credential_hash' => hash('sha256', $user->password), 'encrypted_proof' => null, 'updated_at' => now()]);
        DB::table('online_store_customer_sessions')->where('store_uuid', $store->id)->where('user_id', $user->id)->delete();
        $this->invalidate($store, (int) $user->id);
        $this->audit($user, (int) $row->id, 'completed');

        return ['password_reset' => true, 'replayed' => false];
    }

    private function user(string $email): ?User
    {
        return User::whereRaw('LOWER(email) = ?', [$email])->lockForUpdate()->first();
    }

    private function validUser(?User $user, object $row): bool
    {
        return app(CustomerSessions::class)->eligible($user) && (int) $user->id === (int) $row->user_id && hash_equals($row->credential_hash, hash('sha256', $user->password));
    }

    private function identity(Store $store, string $email): string
    {
        return hash('sha256', $store->id.'|'.$email);
    }

    private function invalidate(Store $store, int $user): void
    {
        $rows = DB::table('online_store_customer_recovery')->where('store_uuid', $store->id)->where('user_id', $user)->whereNull('used_at');
        $ids = (clone $rows)->pluck('id')->all();
        $rows->update(['used_at' => now(), 'encrypted_proof' => null, 'updated_at' => now()]);
        $this->clearDelivery($store, $ids, 'superseded');
    }

    private function clearDelivery(Store $store, array $ids, string $status): void
    {
        DB::table('online_store_customer_recovery_outbox')->where('store_uuid', $store->id)->whereIn('challenge_id', $ids)->whereNotNull('encrypted_payload')
            ->update(['status' => $status, 'encrypted_payload' => null, 'updated_at' => now()]);
    }

    private function limit(Store $store, string $email, string $ip, string $action, int $identityMax, int $ipMax): bool
    {
        $limiter = new RateLimiter(Cache::store('file'));
        $identity = 'customer-recovery:'.hash('sha256', $store->id.'|'.$email.'|'.$action);
        $network = 'customer-recovery-ip:'.hash('sha256', $store->id.'|'.$ip.'|'.$action);
        $allowed = ! $limiter->tooManyAttempts($identity, $identityMax) && ! $limiter->tooManyAttempts($network, $ipMax);
        $limiter->hit($identity, 900);
        $limiter->hit($network, 900);

        return $allowed;
    }

    private function invalid(): never
    {
        throw ValidationException::withMessages(['recovery' => ['Recovery details are invalid or expired.']]);
    }

    private function audit(User $user, int $id, string $stage): void
    {
        app(OnlineStoreAuditService::class)->record($user, 'updated', 'customer_recovery', $id, null, ['stage' => $stage]);
    }
}
