<?php

namespace App\Services\Platform;

use App\Models\Platform\PlatformUser;
use App\Tenancy\Runtime\AccountMail;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Carbon;

final class AccountRecovery
{
    public function request(string $email, string $ip): void
    {
        if (! app(AccountMail::class)->ready()) {
            throw new TenantAccessDenied('account_mail_unavailable', 503);
        }
        if (! $this->permitted('request', $email, $ip, 3, 20)) {
            return;
        }
        $code = (string) random_int(100000, 999999);
        $hash = Hash::make($code);
        DB::connection('platform')->transaction(function () use ($email, $code, $hash): void {
            $user = PlatformUser::where('email', $email)->where('status', 'active')->lockForUpdate()->first();
            if (! $user) {
                return;
            }
            $query = $this->records()->where('platform_user_id', $user->id);
            $last = $query->first();
            if ($last && Carbon::parse($last->created_at)->gt(now()->subMinute())) {
                return;
            }
            $this->records()->updateOrInsert(['platform_user_id' => $user->id], [
                'user_version' => $user->auth_version,
                'identity_hash' => hash('sha256', $email),
                'code_hash' => $hash,
                'encrypted_code' => Crypt::encryptString($code),
                'status' => 'pending',
                'attempts' => 0,
                'expires_at' => now()->addMinutes(10),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
    }

    public function reset(string $email, string $code, string $password, string $ip): void
    {
        if (! $this->permitted('reset', $email, $ip, 10, 50)) {
            throw new TenantAccessDenied('account_recovery_code_invalid', 422);
        }
        $updated = DB::connection('platform')->transaction(function () use ($email, $code, $password): bool {
            $user = PlatformUser::where('email', $email)->where('status', 'active')->lockForUpdate()->first();
            if (! $user) {
                Hash::make($code);

                return false;
            }
            $query = $this->records()->where('platform_user_id', $user->id);
            $row = (clone $query)->lockForUpdate()->first();
            if (! $this->valid($user, $row) || $row->attempts >= 5
                || ! in_array($row->status, ['sending', 'sent', 'unknown'], true)) {
                Hash::make($code);

                return false;
            }
            if (! Hash::check($code, $row->code_hash)) {
                $query->increment('attempts');

                return false;
            }
            $user->update(['password' => $password]);
            $query->update(['status' => 'used', 'encrypted_code' => null, 'updated_at' => now()]);
            app(PlatformAudit::class)->record('identity.password_reset', $user, actorId: $user->id);

            return true;
        });
        if (! $updated) {
            throw new TenantAccessDenied('account_recovery_code_invalid', 422);
        }
    }

    public function deliver(string $userId, AccountMail $mailer): string
    {
        $material = DB::connection('platform')->transaction(function () use ($userId) {
            $user = PlatformUser::lockForUpdate()->find($userId);
            $query = $this->records()->where('platform_user_id', $userId)->where('status', 'pending');
            $row = (clone $query)->lockForUpdate()->first();
            if (! $row) {
                return null;
            }
            if (! $this->valid($user, $row)) {
                $query->update(['status' => 'expired', 'encrypted_code' => null, 'updated_at' => now()]);

                return null;
            }
            $code = Crypt::decryptString($row->encrypted_code);
            $query->update(['status' => 'sending', 'encrypted_code' => null, 'updated_at' => now()]);

            return ['email' => $user->email, 'code' => $code, 'hash' => $row->code_hash];
        });
        if (! $material) {
            return 'skipped';
        }
        try {
            $mailer->send($material['email'], 'رمز استعادة حساب المنصة',
                'رمز استعادة حسابك: '.$material['code']."\n".'صالح لمدة 10 دقائق.');
            $status = 'sent';
        } catch (\Throwable) {
            $status = 'unknown';
        }
        $this->records()->where('platform_user_id', $userId)->where('status', 'sending')
            ->where('code_hash', $material['hash'])->update(['status' => $status, 'updated_at' => now()]);

        return $status;
    }

    private function valid(?PlatformUser $user, ?object $row): bool
    {
        return $user && $row && $user->status === 'active' && $row->user_version === $user->auth_version
            && hash_equals($row->identity_hash, hash('sha256', strtolower($user->email))) && Carbon::parse($row->expires_at)->isFuture();
    }

    private function records()
    {
        return DB::connection('platform')->table('platform_account_recoveries');
    }

    private function permitted(string $action, string $email, string $ip, int $perEmail, int $perIp): bool
    {
        $limiter = new RateLimiter(Cache::store('file'));
        $identity = 'account-recovery:'.$action.':'.hash('sha256', $email);
        $network = 'account-recovery:'.$action.':ip:'.hash('sha256', $ip);
        if ($limiter->tooManyAttempts($identity, $perEmail) || $limiter->tooManyAttempts($network, $perIp)) {
            return false;
        }
        $limiter->hit($identity, 900);
        $limiter->hit($network, 900);

        return true;
    }
}
