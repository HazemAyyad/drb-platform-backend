<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Services\Platform\PlatformAudit;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

class PlatformAuthController extends Controller
{
    public function show()
    {
        return Auth::guard('platform')->user()?->canManagePlatform()
            ? redirect()->route('platform.dashboard') : view('platform.login');
    }

    public function login(Request $request, PlatformAudit $audit)
    {
        $email = strtolower(trim((string) $request->input('email')));
        $request->merge(['email' => $email]);
        $data = $request->validate(['email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:256']]);
        // Explicit local cache, never a default cache backed by a tenant DB.
        $limiter = new RateLimiter(Cache::store('file'));
        $key = 'platform-login:'.hash('sha256', $email.'|'.$request->ip());
        $ipKey = 'platform-login-ip:'.hash('sha256', (string) $request->ip());
        if ($limiter->tooManyAttempts($key, 5) || $limiter->tooManyAttempts($ipKey, 20)) {
            abort(429, 'محاولات كثيرة. يرجى المحاولة بعد دقيقة.');
        }
        $guard = Auth::guard('platform');
        if (! $guard->attempt($data + ['status' => 'active', 'is_super_admin' => true], false)) {
            $limiter->hit($key, 60);
            $limiter->hit($ipKey, 60);
            $audit->record('auth.login_failed', after: ['identity_hash' => hash('sha256', $email)]);
            throw ValidationException::withMessages(['email' => 'بيانات الدخول غير صحيحة أو الحساب غير متاح.']);
        }
        $request->session()->regenerate();
        try {
            $audit->record('auth.login', $guard->user());
        } catch (\Throwable $error) {
            $guard->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            throw $error;
        }
        $limiter->clear($key);

        return redirect()->route('platform.dashboard');
    }

    public function logout(Request $request, PlatformAudit $audit)
    {
        try {
            $audit->record('auth.logout', Auth::guard('platform')->user());
        } finally {
            Auth::guard('platform')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return redirect()->route('platform.login');
    }
}
