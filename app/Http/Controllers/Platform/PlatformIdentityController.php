<?php

namespace App\Http\Controllers\Platform;

use App\Services\Platform\StoreActivity;

use App\Http\Controllers\Controller;
use App\Models\Platform\PlatformAuditLog;
use App\Models\Platform\OrganizationMembership;
use App\Models\Platform\PlatformSession;
use App\Models\Platform\PlatformUser;
use App\Models\Platform\Store;
use App\Models\Platform\StoreAccessToken;
use App\Models\Platform\StoreBranding;
use App\Models\Platform\StoreInvitation;
use App\Models\Platform\StoreMembership;
use App\Models\Platform\SupportAccessSession;
use App\Services\Platform\Branding;
use App\Services\Platform\CentralIdentity;
use App\Services\Platform\PlatformApiContext;
use App\Services\Platform\PlatformAudit;
use App\Services\Platform\StoreIdentity;
use App\Services\Platform\SupportAccess;
use App\Tenancy\Operations\StoreOperationLock;
use App\Tenancy\StoreResolver;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Cache\RateLimiter;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PlatformIdentityController extends Controller
{
    public function login(Request $request)
    {
        $data = $request->validate(['email' => 'required|email|max:255', 'password' => 'required|string|max:200', 'remember' => 'sometimes|boolean']);
        $email = strtolower(trim($data['email']));
        $limiter = new RateLimiter(Cache::store('file'));
        $key = 'central-login:'.hash('sha256', $email.'|'.$request->ip());
        $ipKey = 'central-login-ip:'.$request->ip();
        if ($limiter->tooManyAttempts($key, 5) || $limiter->tooManyAttempts($ipKey, 20)) {
            throw new TenantAccessDenied('login_rate_limited', 429);
        }
        $limiter->hit($key, 60);
        $limiter->hit($ipKey, 60);
        $user = PlatformUser::where('email', $email)->first();
        if (! $user) {
            Hash::make($data['password']);
        }
        if (! $user || $user->status !== 'active' || ! Hash::check($data['password'], $user->password)) {
            app(PlatformAudit::class)->record('identity.login_failed');
            throw new TenantAccessDenied('invalid_credentials', 401);
        }
        $limiter->clear($key);
        $issued = app(CentralIdentity::class)->issue($user, (bool) ($data['remember'] ?? false));
        app(PlatformAudit::class)->record('identity.login', $issued['session'], null, null, $user->id);

        return response()->json(['platform_token' => $issued['token'], 'expires_at' => $issued['session']->expires_at,
            'remember' => $issued['session']->remember, 'user' => $user]);
    }

    public function me(PlatformApiContext $context)
    {
        $session = app(CentralIdentity::class)->touch($context->session);

        return response()->json(['user' => $context->user, 'expires_at' => $session->expires_at, 'remember' => $session->remember]);
    }

    public function logout(PlatformApiContext $context)
    {
        app(CentralIdentity::class)->logout($context->session);

        return response()->json(['status' => 'success']);
    }

    public function selfProfile(Request $request, PlatformApiContext $context)
    {
        $user = $context->user;
        if ($request->isMethod('patch')) {
            $data = $request->validate([
                'photo_base64' => 'present|nullable|string|max:262144',
            ]);
            $photo = $data['photo_base64'] === null ? null
                : $this->selfPhoto($data['photo_base64']);
            $user->forceFill(['photo_base64' => $photo])->save();
            app(PlatformAudit::class)->record('identity.self_photo_updated', $user);
        }

        return response()->json(['user' => [
            'id' => $user->id, 'name' => $user->name, 'email' => $user->email,
            'phone' => $user->phone, 'photo_base64' => $user->photo_base64,
        ]]);
    }

    private function selfPhoto(string $base64): string
    {
        $bytes = base64_decode($base64, true);
        $size = $bytes === false ? false : @getimagesizefromstring($bytes);
        if (! $size || strlen($bytes) > 196608 || max($size[0], $size[1]) > 1024
            || ! in_array($size['mime'], ['image/png', 'image/jpeg', 'image/webp'], true)) {
            throw ValidationException::withMessages(['photo_base64' => 'اختر صورة PNG أو JPEG أو WebP صالحة.']);
        }
        $source = @imagecreatefromstring($bytes);
        if ($source === false) {
            throw ValidationException::withMessages(['photo_base64' => 'تعذّر قراءة الصورة.']);
        }
        $ratio = min(1, 240 / max($size[0], $size[1]));
        $width = max(1, (int) round($size[0] * $ratio));
        $height = max(1, (int) round($size[1] * $ratio));
        $target = imagecreatetruecolor($width, $height);
        imagefill($target, 0, 0, imagecolorallocate($target, 255, 255, 255));
        imagecopyresampled($target, $source, 0, 0, 0, 0, $width, $height, $size[0], $size[1]);
        ob_start();
        imagepng($target);
        $png = ob_get_clean();
        imagedestroy($source);
        imagedestroy($target);

        return base64_encode($png);
    }

    public function logoutAll(PlatformApiContext $context)
    {
        DB::connection('platform')->transaction(function () use ($context): void {
            $context->user->forceFill(['auth_version' => (string) Str::uuid()])->save();
            PlatformSession::where('platform_user_id', $context->user->id)->update(['revoked_at' => now()]);
            SupportAccessSession::where('platform_user_id', $context->user->id)->whereNull('ended_at')->update(['ended_at' => now()]);
            StoreAccessToken::where('platform_user_id', $context->user->id)->delete();
            app(PlatformAudit::class)->record('identity.logout_all', $context->user);
        });

        return response()->json(['status' => 'success']);
    }

    public function stores(PlatformApiContext $context)
    {
        $rows = [];
        $memberships = StoreMembership::with('store.organization')->where('platform_user_id', $context->user->id)->where('status', 'active')->get();
        $brands = StoreBranding::whereIn('store_id', $memberships->pluck('store_id'))->get()->keyBy('store_id');
        $lastEntries = PlatformAuditLog::where('actor_id', $context->user->id)
            ->where('action', 'identity.store_switched')
            ->where('subject_type', class_basename(StoreMembership::class))
            ->whereIn('subject_id', $memberships->modelKeys())
            ->selectRaw('subject_id, MAX(created_at) AS last_entered_at')
            ->groupBy('subject_id')
            ->pluck('last_entered_at', 'subject_id');
        $branding = app(Branding::class);
        foreach ($memberships as $membership) {
            $store = $membership->store;
            if (! $store) {
                continue;
            }
            $available = true;
            try {
                app(StoreResolver::class)->requireMembership($membership);
            } catch (TenantAccessDenied) {
                $available = false;
            }
            $brand = $brands->get($store->id);
            $lastEnteredAt = $lastEntries->get($membership->id);
            $rows[] = ['id' => $store->id, 'organization_id' => $store->organization_id,
                'organization_name' => $store->organization?->name, 'name' => $store->name,
                'business_type' => $store->business_type,
                'workspace' => StoreActivity::workspace($store),
                'display_name' => $brand?->customized ? $brand->display_name : $store->name,
                'branding' => $branding->pickerPayload($store, $brand),
                'last_entered_at' => $lastEnteredAt === null ? null : Carbon::parse($lastEnteredAt)->toISOString(),
                'slug' => $store->slug, 'role' => $membership->role, 'status' => $store->status, 'available' => $available];
        }

        return response()->json([
            'stores' => $rows,
            'owned_organizations' => OrganizationStoresController::ownedBy($context->user)->orderBy('name')->get()
                ->map(fn ($organization) => $organization->only(['id', 'name', 'preferred_business_type']) + [
                    'creatable_business_types' => StoreActivity::creatable(),
                ]),
            'store_invitation_expires_at' => StoreInvitation::where('email', strtolower($context->user->email))
                ->whereIn('status', ['pending', 'accepting'])->where('expires_at', '>', now())
                ->orderByDesc('expires_at')->first(['expires_at'])?->expires_at,
        ]);
    }

    public function switchStore(string $store, PlatformApiContext $context)
    {
        $token = app(StoreIdentity::class)->switchStore($context, $store);

        $grant = \App\Models\Platform\StoreAccessToken::findOrFail(substr(explode('.', $token)[0], 4));

        $extra = [];
        if (request()->header('X-Store-Bootstrap') === '1') {
            $membership = app(StoreIdentity::class)->member($context->user, $store);
            $extra['workspace'] = StoreActivity::workspace($membership->store);
            $extra['branding'] = app(Branding::class)->payload($membership->store);
            $logo = $extra['branding']['logo_base64'] ?? null;
            if (is_string($logo) && $logo !== '' && hash_equals(hash('sha256', $logo),
                (string) request()->header('X-Store-Logo-SHA256'))) {
                unset($extra['branding']['logo_base64']);
                $extra['branding']['reuse_logo'] = true;
            }
        }

        return response()->json($extra + ['store_id' => $store, 'store_token' => $token,
            'expires_in' => max(0, $grant->expires_at->getTimestamp() - now()->getTimestamp()),
            'expires_at' => $grant->expires_at->toISOString(), 'clear_store_state' => true]);
    }

    public function bootstrap(string $store, PlatformApiContext $context)
    {
        $membership = app(StoreIdentity::class)->member($context->user, $store);

        return response()->json(['store' => $membership->store, 'role' => $membership->role,
            'workspace' => StoreActivity::workspace($membership->store),
            'branding' => app(Branding::class)->payload($membership->store), 'api_prefix' => '/api', 'store_token_required' => true]);
    }

    public function renewStore(string $store, Request $request, PlatformApiContext $context)
    {
        $data = $request->validate(['store_token' => 'required|string|max:120']);
        $token = app(StoreIdentity::class)->renewStore($context, $store, $data['store_token']);

        return response()->json(['store_id' => $store, 'expires_at' => $token->expires_at->toISOString()]);
    }

    public function members(string $store, PlatformApiContext $context)
    {
        app(StoreIdentity::class)->member($context->user, $store, true);

        $members = StoreMembership::with('user')->where('store_id', $store)->get();
        foreach ($members as $member) {
            if ($member->role === 'manager' && $member->user) {
                $member->user->makeVisible('photo_base64');
                $member->setAttribute('can_edit_profile', $this->canEditManager($member, $member->user));
            }
        }

        return response()->json(['memberships' => $members]);
    }

    public function updateManagerProfile(Request $request, string $store, string $member, PlatformApiContext $context)
    {
        app(StoreIdentity::class)->member($context->user, $store, true);
        $data = $request->validate([
            'name' => 'required|string|max:255', 'email' => 'required|email|max:255',
            'phone' => ['nullable', 'regex:/^\+?[0-9][0-9 ()-]{5,30}$/D'],
            'password' => 'nullable|string|min:12|max:72',
            'photo_base64' => 'nullable|string|max:262144',
        ]);
        $data['email'] = strtolower($data['email']);
        if (isset($data['password']) && strlen($data['password']) > 72) {
            throw ValidationException::withMessages(['password' => 'كلمة المرور أطول من الحد المسموح.']);
        }
        $profile = array_intersect_key($data, array_flip(['name', 'email', 'phone']));

        try {
            return app(StoreOperationLock::class)->run($store, function () use ($store, $member, $context, $data, $profile) {
                app(StoreIdentity::class)->member($context->user, $store, true);

                return DB::connection('platform')->transaction(function () use ($store, $member, $context, $data, $profile) {
                    $record = StoreMembership::where('store_id', $store)->where('role', 'manager')->findOrFail($member);
                    $user = PlatformUser::lockForUpdate()->findOrFail($record->platform_user_id);
                    if (! $this->canEditManager($record, $user)) {
                        throw new TenantAccessDenied('manager_profile_requires_review', 409);
                    }
                    $before = $user->only(array_keys($profile));
                    $user->fill($profile);
                    $credentialsChanged = isset($data['password']) || $user->isDirty('email');
                    if (isset($data['password'])) {
                        $user->password = $data['password'];
                    }
                    if ($credentialsChanged) {
                        $user->auth_version = (string) Str::uuid();
                        PlatformSession::where('platform_user_id', $user->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
                        StoreAccessToken::where('platform_user_id', $user->id)->delete();
                    }
                    if (isset($data['photo_base64'])) {
                        $user->photo_base64 = app(Branding::class)->raster($data['photo_base64'], 'photo_base64');
                    }
                    $user->save();
                    app(PlatformAudit::class)->record('identity.manager_profile_updated', $record, $before, $profile + [
                        'password_updated' => isset($data['password']), 'photo_updated' => isset($data['photo_base64']),
                    ], $context->user->id);

                    return response()->json(['status' => 'success']);
                });
            });
        } catch (UniqueConstraintViolationException $error) {
            if (! PlatformUser::where('email', $data['email'])->exists()) {
                throw $error;
            }
            throw ValidationException::withMessages(['email' => 'البريد الإلكتروني مرتبط بحساب آخر.']);
        }
    }

    private function canEditManager(StoreMembership $member, PlatformUser $user): bool
    {
        return in_array($member->status, ['active', 'suspended'], true)
            && $user->status === 'active' && ! $user->is_super_admin && ! $user->can_write_support
            && ! StoreMembership::where('platform_user_id', $user->id)->where('id', '!=', $member->id)->where('status', '!=', 'revoked')->exists()
            && ! OrganizationMembership::where('platform_user_id', $user->id)->where('status', '!=', 'revoked')->exists()
            && ! StoreInvitation::where('accepted_by', $user->id)->where('status', 'accepting')->exists();
    }

    public function updateMember(Request $request, string $store, string $member, PlatformApiContext $context)
    {
        $data = $request->validate(['status' => 'required|in:active,suspended', 'role' => 'prohibited', 'tenant_user_id' => 'prohibited']);

        return app(StoreOperationLock::class)->run($store, function () use ($store, $member, $context, $data) {
            app(StoreIdentity::class)->member($context->user, $store, true);
            $record = StoreMembership::where('store_id', $store)->findOrFail($member);
            if ($record->role === 'owner') {
                throw new TenantAccessDenied('owner_membership_protected');
            }
            DB::connection('platform')->transaction(function () use ($record, $data): void {
                $before = $record->only(['status']);
                $record->update($data);
                app(PlatformAudit::class)->record('identity.membership_updated', $record, $before, $data);
            });

            return response()->json(['membership' => $record]);
        });
    }

    public function invite(Request $request, string $store, PlatformApiContext $context)
    {
        $data = $request->validate(['email' => 'required|email|max:255', 'role' => 'required|in:manager,employee']);

        return response()->json(app(StoreIdentity::class)->invite($context->user, $store, $data['email'], $data['role']), 201);
    }

    public function invitations(string $store, PlatformApiContext $context)
    {
        app(StoreIdentity::class)->member($context->user, $store, true);

        return response()->json(['invitations' => StoreInvitation::where('store_id', $store)->latest()->limit(100)->get()]);
    }

    public function revokeInvitation(string $store, string $invitation, PlatformApiContext $context)
    {
        return app(StoreOperationLock::class)->run($store, function () use ($store, $invitation, $context) {
            app(StoreIdentity::class)->member($context->user, $store, true);
            $record = StoreInvitation::where('store_id', $store)->findOrFail($invitation);
            if ($record->status === 'accepted') {
                throw new TenantAccessDenied('invitation_already_accepted', 409);
            }
            DB::connection('platform')->transaction(function () use ($record): void {
                $record->update(['status' => 'revoked', 'encrypted_mail_token' => null]);
                app(PlatformAudit::class)->record('identity.invitation_revoked', $record);
            });

            return response()->json(['status' => 'success']);
        });
    }

    public function accept(Request $request, string $invitation, PlatformApiContext $context)
    {
        $data = $request->validate(['invitation_token' => 'required|string|size:64', 'name' => 'nullable|string|max:255',
            'password' => 'nullable|string|min:12|max:200|confirmed']);
        $member = app(StoreIdentity::class)->accept($invitation, $data['invitation_token'], $data, $context->user);

        return response()->json(['membership' => $member, 'login_required' => true], 201);
    }

    public function checkInvitation(Request $request, string $invitation, PlatformApiContext $context)
    {
        $data = $request->validate(['invitation_token' => 'required|string|size:64']);
        $invite = app(StoreIdentity::class)->checkInvitation($invitation, $data['invitation_token'], $context->user);

        return response()->json(['available' => true, 'expires_at' => $invite->expires_at]);
    }

    public function support(Request $request, PlatformApiContext $context)
    {
        $data = $request->validate(['store_id' => 'required|uuid', 'reason' => 'required|string|min:10|max:1000',
            'read_only' => 'prohibited', 'expires_at' => 'prohibited']);

        $store = Store::findOrFail($data['store_id']);
        $issued = app(SupportAccess::class)->create($context, $store, $data['reason']);
        $issued['branding'] = app(Branding::class)->payload($store);

        return response()->json($issued, 201);
    }

    public function elevateSupport(Request $request, string $support, PlatformApiContext $context)
    {
        $data = $request->validate(['write_reason' => 'required|string|min:10|max:1000', 'confirm_write' => 'required|accepted']);
        $record = app(SupportAccess::class)->own($context, $support);
        if (! $context->user->can_write_support) {
            throw new TenantAccessDenied('support_write_permission_required');
        }
        app(StoreOperationLock::class)->run($record->store_id, function () use ($record, $data): void {
            DB::connection('platform')->transaction(function () use ($record, $data): void {
                $record->update(['read_only' => false, 'write_reason' => $data['write_reason']]);
                app(PlatformAudit::class)->record('support.write_enabled', $record, null, ['write_reason' => $data['write_reason'], 'store_id' => $record->store_id]);
            });
        });

        return response()->json(['support' => $record, 'banner' => 'جلسة دعم مؤقتة — التعديل مفعل']);
    }

    public function endSupport(string $support, PlatformApiContext $context)
    {
        $record = app(SupportAccess::class)->own($context, $support);
        app(StoreOperationLock::class)->run($record->store_id, function () use ($record): void {
            DB::connection('platform')->transaction(function () use ($record): void {
                $record->update(['ended_at' => now()]);
                StoreAccessToken::where('support_session_id', $record->id)->delete();
                app(PlatformAudit::class)->record('support.ended', $record);
            });
        });

        return response()->json(['status' => 'success']);
    }
}
