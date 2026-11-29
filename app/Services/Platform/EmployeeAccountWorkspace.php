<?php

namespace App\Services\Platform;

use App\Models\EmployeeDetail;
use App\Models\Platform\OrganizationMembership;
use App\Models\Platform\PlatformAuditLog;
use App\Models\Platform\PlatformUser;
use App\Models\Platform\StoreAccessToken;
use App\Models\Platform\StoreMembership;
use App\Models\User;
use App\Tenancy\TenantAccessDenied;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/** Credential changes are allowed only for an exclusive, non-privileged employee identity. */
final class EmployeeAccountWorkspace
{
    public static function pending(int $localUserId): bool
    {
        return Schema::hasTable('employee_identity_outbox') && DB::table('employee_identity_outbox')
            ->where('tenant_user_id', $localUserId)->whereNull('applied_at')->exists();
    }

    private const ACTIONS = ['api/create/employee' => 'create', 'api/edit/employee' => 'edit',
        'api/employee/change-password' => 'password', 'api/delete/employee' => 'delete',
        'api/suspend/employee' => 'suspend', 'api/restore/suspended/employee' => 'restore'];

    public function plan(Request $request): ?array
    {
        $action = self::ACTIONS[$request->path()] ?? null;
        if ($action === null) {
            return null;
        }
        $this->assertClaimed();
        if (! Schema::hasTable('employee_identity_outbox')) {
            throw new TenantAccessDenied('employee_identity_not_ready', 503);
        }
        $context = app(TenantContext::class);
        $plan = ['action' => $action, 'actor_id' => $context->token()->platform_user_id,
            'store_id' => $context->store()->id, 'central_id' => null, 'membership_id' => null, 'member_version' => null, 'old_hash' => null];
        if ($action === 'create') {
            $request->validate(['email' => ['required', 'string', 'email', 'max:255']]);
            if ($this->emailIdentity($request->string('email')->toString())) {
                $this->review();
            }

            return $plan;
        }
        $request->validate(['employee_id' => ['required', 'integer', 'exists:employee_details,id']]);
        $employee = EmployeeDetail::with('user')->findOrFail($request->integer('employee_id'));
        $local = $employee->user;
        if (! $local || $local->type !== 'employee') {
            $this->review();
        }
        if (DB::table('employee_identity_outbox')->where('tenant_user_id', $local->id)->whereNull('applied_at')->exists()) {
            throw new TenantAccessDenied('employee_identity_sync_pending', 409);
        }
        $plan['tenant_user_id'] = $local->id;
        $member = StoreMembership::where('store_id', $plan['store_id'])->where('tenant_user_id', $local->id)->first();
        if ($member && ($member->role !== 'employee' || ! $member->user || $member->user->is_super_admin || $member->user->status !== 'active'
            || ! in_array($member->status, ['active', 'suspended'], true))) {
            $this->review();
        }
        if ($member?->status === 'suspended' && (! $employee->is_suspended || ! PlatformAuditLog::where('action', 'identity.employee_synced')
            ->where('after->store_id', $plan['store_id'])->where('after->tenant_user_id', $local->id)->where('after->change', 'suspend')
            ->where('after->membership_version', $member->auth_version)->exists())) {
            $this->review();
        }
        $plan['central_id'] = $member?->platform_user_id;
        $plan['membership_id'] = $member?->id;
        $plan['member_version'] = $member?->auth_version;
        if (in_array($action, ['delete', 'suspend', 'restore'], true)) {
            return $member ? $plan : null;
        }
        $email = strtolower(trim((string) $request->input('email', $local->email)));
        if ($action === 'edit' && $email === strtolower(trim($local->email))) {
            return null;
        }
        if ($member) {
            $this->exclusive($member->user);
            if (! hash_equals($member->user->password, $local->password)) {
                $this->review();
            }
            $plan['old_hash'] = $member->user->password;
            $collision = $this->emailIdentity($email);
            if ($collision && $collision->id !== $member->platform_user_id) {
                $this->review();
            }
        } elseif ($this->emailIdentity($email)) {
            $this->review();
        }

        return $plan;
    }

    private function emailIdentity(string $email): ?PlatformUser
    {
        return PlatformUser::whereRaw('LOWER(email) = ?', [strtolower(trim($email))])->first();
    }

    private function exclusive(PlatformUser $user): void
    {
        if ($user->status !== 'active' || $user->is_super_admin || StoreMembership::where('platform_user_id', $user->id)->lockForUpdate()->get()->count() !== 1
            || OrganizationMembership::where('platform_user_id', $user->id)->lockForUpdate()->get()->isNotEmpty()) {
            $this->review();
        }
    }

    private function review(): never
    {
        throw new TenantAccessDenied('employee_account_identity_requires_review', 409);
    }

    private function assertClaimed(): void
    {
        if (! Schema::hasTable('_retail_platform_identity')) {
            $this->review();
        }
        $rows = DB::table('_retail_platform_identity')->get();
        if ($rows->count() !== 1 || $rows->first()->store_uuid !== app(TenantContext::class)->store()->id) {
            $this->review();
        }
    }

    public function record(?array $plan, array $response, string $operation): void
    {
        if ($plan === null) {
            return;
        }
        $employee = $plan['action'] === 'create'
            ? EmployeeDetail::findOrFail((int) $response['employee_id'])
            : EmployeeDetail::withTrashed()->where('user_id', $plan['tenant_user_id'])->firstOrFail();
        $local = User::withTrashed()->findOrFail($employee->user_id);
        $plan += ['tenant_user_id' => $local->id];
        $plan['email'] = strtolower(trim($local->email));
        $plan['name'] = $local->name;
        $plan['password'] = $local->password; // hash only; the encrypted record never contains a raw password
        $plan['local_version'] = $this->version($local, $employee);
        $plan['membership_status'] = $local->trashed() || $employee->trashed() ? 'revoked' : ($employee->is_suspended ? 'suspended' : 'active');
        $plan['next_member_version'] = (string) Str::uuid();
        DB::table('employee_identity_outbox')->insert(['id' => $operation, 'tenant_user_id' => $local->id,
            'encrypted_plan' => Crypt::encryptString(json_encode($plan, JSON_THROW_ON_ERROR)), 'applied_at' => null, 'created_at' => now()]);
    }

    private function version(User $local, EmployeeDetail $employee): string
    {
        return hash('sha256', json_encode([$local->email, $local->password, (string) $local->deleted_at,
            (bool) $employee->is_suspended, (string) $employee->deleted_at], JSON_THROW_ON_ERROR));
    }

    public function applyPending(?string $operation = null): int
    {
        if (! Schema::hasTable('employee_identity_outbox')) {
            return 0;
        }
        $rows = DB::table('employee_identity_outbox')->whereNull('applied_at')->when($operation, fn ($q) => $q->where('id', $operation))
            ->orderBy('created_at')->orderBy('id')->limit(100)->get();
        $count = 0;
        foreach ($rows as $row) {
            try {
                $this->applyRow($row);
                $count++;
            } catch (\Throwable $error) {
                DB::table('employee_identity_outbox')->where('id', $row->id)->update(['error_code' => $error instanceof TenantAccessDenied ? 'identity_review_required' : 'identity_sync_unavailable']);
                if ($operation !== null) {
                    throw $error;
                }
            }
        }

        return $count;
    }

    private function applyRow(object $row): void
    {
        $this->assertClaimed();
        $plan = json_decode(Crypt::decryptString($row->encrypted_plan), true, flags: JSON_THROW_ON_ERROR);
        if ($plan['store_id'] !== app(TenantContext::class)->store()->id) {
            $this->review();
        }
        $local = User::withTrashed()->findOrFail($plan['tenant_user_id']);
        $employee = EmployeeDetail::withTrashed()->where('user_id', $local->id)->firstOrFail();
        if (! hash_equals($plan['local_version'], $this->version($local, $employee))) {
            $this->review();
        }
        DB::connection('platform')->transaction(function () use ($plan, $row) {
            $seen = PlatformAuditLog::where('action', 'identity.employee_synced')->where('subject_type', 'EmployeeIdentityOperation')
                ->where('subject_id', $row->id)->where('after->store_id', $plan['store_id'])->exists();
            if ($seen) {
                return;
            }
            $central = $plan['central_id'] ? PlatformUser::lockForUpdate()->findOrFail($plan['central_id']) : null;
            $member = $plan['membership_id'] ? StoreMembership::lockForUpdate()->findOrFail($plan['membership_id']) : null;
            if ($member && ($member->store_id !== $plan['store_id'] || $member->tenant_user_id !== $plan['tenant_user_id']
                || $member->platform_user_id !== $central?->id || $member->role !== 'employee' || $central->is_super_admin
                || $member->auth_version !== $plan['member_version'])) {
                $this->review();
            }
            if (in_array($plan['action'], ['create', 'edit', 'password'], true)) {
                if (! in_array(password_get_info($plan['password'])['algoName'], ['bcrypt', 'argon2i', 'argon2id'], true)) {
                    $this->review();
                }
                $collision = $this->emailIdentity($plan['email']);
                if ($collision && $collision->id !== $central?->id) {
                    $this->review();
                }
                if ($central) {
                    $this->exclusive($central);
                    if (! hash_equals($central->password, (string) $plan['old_hash'])) {
                        $this->review();
                    }
                    $central->forceFill(['name' => $plan['name'], 'email' => $plan['email'], 'password' => $plan['password'], 'auth_version' => (string) Str::uuid()])->save();
                } else {
                    $central = PlatformUser::create(['name' => $plan['name'], 'email' => $plan['email'], 'password' => $plan['password'], 'status' => 'active', 'is_super_admin' => false]);
                    $member = StoreMembership::create(['store_id' => $plan['store_id'], 'tenant_user_id' => $plan['tenant_user_id'], 'platform_user_id' => $central->id, 'role' => 'employee', 'status' => 'active']);
                }
            } elseif (! $central || ! $member || $central->status !== 'active') {
                $this->review();
            }
            $status = $plan['membership_status'];
            $member->forceFill(['status' => $status, 'auth_version' => $plan['next_member_version']])->save();
            StoreAccessToken::where('store_id', $plan['store_id'])->where('membership_id', $member->id)->delete();
            DB::connection('platform')->table('platform_push_devices')->where(['store_id' => $plan['store_id'], 'actor_kind' => 'admin', 'actor_id' => $central->id])->update(['revoked_at' => now(), 'updated_at' => now()]);
            PlatformAuditLog::create(['action' => 'identity.employee_synced', 'actor_id' => $plan['actor_id'], 'subject_type' => 'EmployeeIdentityOperation', 'subject_id' => $row->id,
                'after' => ['store_id' => $plan['store_id'], 'tenant_user_id' => $plan['tenant_user_id'], 'change' => $plan['action'], 'membership_version' => $member->auth_version]]);
        });
        DB::table('employee_identity_outbox')->where('id', $row->id)->update(['applied_at' => now(), 'error_code' => null]);
    }
}
