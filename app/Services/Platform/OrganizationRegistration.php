<?php

namespace App\Services\Platform;

use App\Models\Platform\Organization;
use App\Models\Platform\OrganizationMembership;
use App\Models\Platform\Plan;
use App\Models\Platform\PlatformUser;
use App\Tenancy\Operations\TenantOperations;
use App\Tenancy\Runtime\AccountMail;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Cache\RateLimiter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

final class OrganizationRegistration
{
    public function available(): bool
    {
        return app(AccountMail::class)->ready()
            && app(TenantOperations::class)->canQueueOrganizationProvision()
            && $this->plan()->exists();
    }

    public function start(array $data, string $ip): string
    {
        if (! $this->available()) {
            throw new TenantAccessDenied('organization_registration_unavailable', 503);
        }
        $this->limit('start', $data['email'], $ip, 3, 20);
        $id = (string) Str::uuid();
        $code = (string) random_int(100000, 999999);
        $attributes = [
            'id' => $id,
            'email' => $data['email'],
            'owner_name' => $data['owner_name'],
            'organization_name' => $data['organization_name'],
            'password_hash' => Hash::make($data['password']),
            'code_hash' => Hash::make($code),
            'encrypted_code' => Crypt::encryptString($code),
            'status' => 'pending',
            'expires_at' => now()->addMinutes(15),
            'created_at' => now(),
            'updated_at' => now(),
        ];
        if (isset($data['preferred_business_type'])) {
            $attributes['preferred_business_type'] = $data['preferred_business_type'];
        }
        // Give the same response for a new address and an existing platform identity.
        if (! PlatformUser::where('email', $data['email'])->exists()) {
            $this->rows()->insert($attributes);
        }

        return $id;
    }

    public function verify(string $id, string $code, string $ip): void
    {
        $this->limit('verify', $id, $ip, 10, 60);
        try {
            $verified = DB::connection('platform')->transaction(function () use ($id, $code): bool {
                $query = $this->rows()->where('id', $id);
                $pending = (clone $query)->lockForUpdate()->first();
                if (! $pending || ! in_array($pending->status, ['sending', 'sent', 'unknown'], true)
                    || $pending->attempts >= 5 || Carbon::parse($pending->expires_at)->isPast()) {
                    return false;
                }
                if (! Hash::check($code, $pending->code_hash)) {
                    $query->increment('attempts');

                    return false;
                }
                $plan = $this->plan()->lockForUpdate()->first();
                if (! $plan || ! app(TenantOperations::class)->canQueueOrganizationProvision()) {
                    throw new TenantAccessDenied('organization_registration_unavailable', 503);
                }
                if (PlatformUser::where('email', $pending->email)->exists()) {
                    $query->delete();

                    return false;
                }
                $owner = PlatformUser::create([
                    'name' => $pending->owner_name,
                    'email' => $pending->email,
                    'password' => $pending->password_hash,
                    'status' => 'active',
                ]);
                $organization = Organization::create([
                    'name' => $pending->organization_name,
                    'billing_email' => $owner->email,
                    'status' => 'active',
                    'new_store_plan_id' => $plan->id,
                ] + (isset($pending->preferred_business_type)
                    ? ['preferred_business_type' => $pending->preferred_business_type]
                    : []));
                OrganizationMembership::create([
                    'organization_id' => $organization->id,
                    'platform_user_id' => $owner->id,
                    'role' => 'owner',
                    'status' => 'active',
                ]);
                app(PlatformAudit::class)->record('organizations.self_registered', $organization, actorId: $owner->id);
                $query->delete();

                return true;
            });
        } catch (UniqueConstraintViolationException $error) {
            $email = $this->rows()->where('id', $id)->value('email');
            if (! $email || ! PlatformUser::where('email', $email)->exists()) {
                throw $error;
            }
            $this->rows()->where('id', $id)->delete();
            $verified = false;
        }
        if (! $verified) {
            throw new TenantAccessDenied('organization_registration_code_invalid', 422);
        }
    }

    public function resend(string $id, string $ip): void
    {
        if (! $this->available()) {
            throw new TenantAccessDenied('organization_registration_unavailable', 503);
        }
        $this->limit('resend', $id, $ip, 3, 20);
        DB::connection('platform')->transaction(function () use ($id): void {
            $query = $this->rows()->where('id', $id);
            $row = (clone $query)->lockForUpdate()->first();
            if (! $row || Carbon::parse($row->expires_at)->isPast()
                || Carbon::parse($row->expires_at)->subMinutes(14)->isFuture()
                || PlatformUser::where('email', $row->email)->exists()) {
                return;
            }
            $code = (string) random_int(100000, 999999);
            $query->update([
                'code_hash' => Hash::make($code),
                'encrypted_code' => Crypt::encryptString($code),
                'status' => 'pending',
                'attempts' => 0,
                'expires_at' => now()->addMinutes(15),
                'updated_at' => now(),
            ]);
        });
    }

    public function pending(): iterable
    {
        $this->rows()->where('expires_at', '<=', now())->delete();

        return $this->rows()->where('status', 'pending')->orderBy('created_at')->limit(10)->pluck('id');
    }

    public function deliver(string $id, AccountMail $mailer): string
    {
        $query = $this->rows()->where('id', $id);
        $row = (clone $query)->where('status', 'pending')->where('expires_at', '>', now())->first();
        if (! $row || PlatformUser::where('email', $row->email)->exists()) {
            return 'skipped';
        }
        $code = Crypt::decryptString($row->encrypted_code);
        $generation = (clone $query)->where('code_hash', $row->code_hash);
        if (! (clone $generation)->where('status', 'pending')->update(['status' => 'sending', 'encrypted_code' => null, 'updated_at' => now()])) {
            return 'skipped';
        }
        try {
            $mailer->send($row->email, 'تأكيد بريد تسجيل المؤسسة',
                "رمز تأكيد تسجيل مؤسستك: {$code}\nالرمز صالح لمدة 15 دقيقة.");
            $status = 'sent';
        } catch (\Throwable) {
            $status = 'unknown';
        }
        $generation->where('status', 'sending')->update(['status' => $status, 'updated_at' => now()]);

        return $status;
    }

    private function plan(): Builder
    {
        return Plan::where('code', config('platform_account_mail.organization_signup_plan_code'))
            ->where('is_active', true)->where('price_minor', 0);
    }

    private function rows(): Query
    {
        return DB::connection('platform')->table('organization_registrations');
    }

    private function limit(string $step, string $key, string $ip, int $perKey, int $perIp): void
    {
        $limiter = new RateLimiter(Cache::store('file'));
        $identity = 'organization-signup:'.$step.':'.hash('sha256', $key);
        $network = 'organization-signup:'.$step.':ip:'.hash('sha256', $ip);
        if ($limiter->tooManyAttempts($identity, $perKey) || $limiter->tooManyAttempts($network, $perIp)) {
            throw new TenantAccessDenied('organization_registration_rate_limited', 429);
        }
        $limiter->hit($identity, 900);
        $limiter->hit($network, 900);
    }
}
