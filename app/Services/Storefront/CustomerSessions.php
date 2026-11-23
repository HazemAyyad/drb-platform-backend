<?php

namespace App\Services\Storefront;

use App\Models\Platform\Store;
use App\Models\User;
use App\Services\OnlineStore\StoreCustomerOnboardingService;
use App\Services\OnlineStore\StoreIdentityService;
use App\Tenancy\TenantAccessDenied;
use Carbon\Carbon;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/** Dedicated customer sessions, stored and resolved only inside the selected tenant. */
final class CustomerSessions
{
    private const DUMMY_HASH = '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi';

    public static function tokenMatches(string $token, string $storeId): bool
    {
        return preg_match('/^rsc_([0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12})\.[0-9a-f]{64}$/D', $token, $match)
            && hash_equals($storeId, $match[1]);
    }

    public function register(Request $request): void
    {
        $data = $this->credentials($request, true);
        $this->throttle($request, $data['email'], registration: true);
        // Include archived and admin emails. Never overwrite or reactivate an account.
        if (User::withTrashed()->whereRaw('LOWER(email) = ?', [$data['email']])->exists()) {
            throw ValidationException::withMessages(['email' => ['Registration is unavailable for these details.']]);
        }
        $user = new User;
        $user->forceFill(['name' => strstr($data['email'], '@', true), 'email' => $data['email'],
            'phone' => $data['phone_number'], 'password' => Hash::make($data['password']),
            'type' => 'User', 'is_blocked' => false])->save();
        // Existing customer/account-link/audit rules; no notifications or external integrations.
        app(StoreCustomerOnboardingService::class)->ensureCustomerAccount($user);
    }

    public function login(Request $request, Store $store): array
    {
        $data = $this->credentials($request, false);
        $key = $this->throttle($request, $data['email']);
        $user = User::query()->whereRaw('LOWER(email) = ?', [$data['email']])->lockForUpdate()->first();
        $valid = Hash::check($data['password'], $user?->password ?? self::DUMMY_HASH);
        if (! $valid || ! $this->eligible($user)) {
            throw new TenantAccessDenied('customer_credentials_invalid', 401);
        }
        $token = 'rsc_'.$store->id.'.'.bin2hex(random_bytes(32));
        $expires = now()->addWeek();
        DB::table('online_store_customer_sessions')->insert(['store_uuid' => $store->id, 'user_id' => $user->id,
            'token_hash' => hash('sha256', $token), 'credential_hash' => hash('sha256', $user->password), 'expires_at' => $expires, 'created_at' => now(), 'updated_at' => now()]);
        $this->limiter()->clear($key);

        return ['token' => $token, 'expires_at' => $expires->toIso8601String(), 'user' => $this->user($user)];
    }

    /** No Sanctum/admin/legacy token lookup and no client-supplied user lookup. */
    public function current(Request $request, Store $store): array
    {
        $token = (string) $request->bearerToken();
        if (! self::tokenMatches($token, $store->id)) {
            throw new TenantAccessDenied('customer_session_invalid', 401);
        }
        $session = DB::table('online_store_customer_sessions')->where('store_uuid', $store->id)
            ->where('token_hash', hash('sha256', $token))->where('expires_at', '>', now())->first();
        $user = $session ? User::find($session->user_id) : null;
        if (! $session || ! $this->eligible($user) || ! hash_equals($session->credential_hash, hash('sha256', $user->password))) {
            throw new TenantAccessDenied('customer_session_invalid', 401);
        }
        foreach (['id', 'user_id', 'UserId', 'customer_id'] as $field) {
            if ($request->exists($field)) {
                throw new TenantAccessDenied('customer_selector_forbidden');
            }
        }

        $roles = $this->roles($user);
        $role = $request->header('X-Store-Account-Role') ?? (in_array('customer', $roles, true) ? 'customer' : 'seller');
        if (! in_array($role, $roles, true)) {
            throw new TenantAccessDenied('customer_account_role_unavailable', 401);
        }
        app(CustomerAccountContext::class)->select((int) $user->id, $role, in_array('seller', $roles, true));

        return ['session_id' => $session->id, 'account_role' => $role, 'expires_at' => Carbon::parse($session->expires_at)->toIso8601String(), 'user' => $this->user($user)];
    }

    public function eligible(?User $user): bool
    {
        return $user && $user->type === 'User' && ! $user->is_blocked
            && $this->roles($user) !== [];
    }

    private function roles(User $user): array
    {
        $links = app(StoreIdentityService::class)->activeLinks($user);

        return array_values(array_filter(['customer', 'seller'], fn ($role) => ($role === 'customer' || config('platform.storefront_wholesale_enabled')) && $links->where('role', $role)->count() === 1));
    }

    public function user(User $user): array
    {
        return ['id' => (int) $user->id, 'name' => (string) $user->name, 'email' => (string) $user->email, 'phone' => $user->phone,
            'avatar' => app(CustomerImages::class)->avatar($user),
            'account_roles' => $this->roles($user)];
    }

    private function credentials(Request $request, bool $registration): array
    {
        $rules = ['email' => ['required', 'string', 'email', 'max:254'], 'password' => ['required', 'string', 'max:128']];
        if ($registration) {
            $rules['password'][] = 'min:8';
            $rules['password'][] = 'confirmed';
            $rules['password_confirmation'] = ['required', 'string', 'max:128'];
            $rules['phone_number'] = ['required', 'string', 'max:32', 'regex:/^\+?[0-9 ()-]{6,32}$/D'];
        }
        $selectors = ['store_id', 'store_uuid', 'tenant_id', 'organization_id', 'organization_uuid'];
        if (array_diff(array_keys($request->all()), [...array_keys($rules), ...$selectors])) {
            throw ValidationException::withMessages(['request' => ['Unsupported customer account fields.']]);
        }
        if (is_string($request->input('email'))) {
            $request->merge(['email' => mb_strtolower(trim($request->input('email')))]);
        }

        return $request->validate($rules);
    }

    private function limiter(): RateLimiter
    {
        return new RateLimiter(Cache::store('file'));
    }

    private function throttle(Request $request, string $email, bool $registration = false): string
    {
        $scope = $request->header('X-Store-ID').'|'.$request->ip();
        $key = 'customer-auth:'.hash('sha256', $scope.'|'.$email.'|'.($registration ? 'register' : 'login'));
        $ip = 'customer-auth-ip:'.hash('sha256', $scope);
        $limiter = $this->limiter();
        if ($limiter->tooManyAttempts($key, 5) || $limiter->tooManyAttempts($ip, 30)) {
            throw new TenantAccessDenied('customer_auth_rate_limited', 429);
        }
        $limiter->hit($key, 60);
        $limiter->hit($ip, 300);

        return $key;
    }
}
