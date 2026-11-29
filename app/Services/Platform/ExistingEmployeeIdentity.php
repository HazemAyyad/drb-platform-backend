<?php

namespace App\Services\Platform;

use App\Models\EmployeeDetail;
use App\Models\Platform\PlatformUser;
use App\Models\Platform\Store;
use App\Models\Platform\StoreMembership;
use App\Models\User;
use App\Tenancy\Operations\StoreOperationLock;
use App\Tenancy\Operations\TenantExecution;
use App\Tenancy\StoreResolver;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Support\Facades\DB;

/** Operator-only enrollment from an already claimed, isolated tenant copy. */
final class ExistingEmployeeIdentity
{
    public function link(string $storeId, int $userId, string $expectedEmail, bool $apply = false): array
    {
        if (config('platform.mode') !== 'platform' || $userId < 1 || ! filter_var($expectedEmail, FILTER_VALIDATE_EMAIL)) {
            throw new TenantAccessDenied('employee_link_scope_required', 422);
        }

        return app(StoreOperationLock::class)->run($storeId, function () use ($storeId, $userId, $expectedEmail, $apply) {
            $store = app(StoreResolver::class)->requireStore(Store::findOrFail($storeId));

            return app(TenantExecution::class)->run($store, function ($connection) use ($store, $userId, $expectedEmail, $apply) {
                $marker = $connection->table('_retail_platform_identity')->get();
                if ($marker->count() !== 1 || $marker->first()->store_uuid !== $store->id) {
                    throw new TenantAccessDenied('employee_link_database_identity_mismatch');
                }
                $local = User::find($userId);
                $employee = $local ? EmployeeDetail::where('user_id', $local->id)->get() : collect();
                if (! $local || $local->type !== 'employee' || $local->is_blocked
                    || strtolower(trim($local->email)) !== strtolower(trim($expectedEmail))
                    || $employee->count() !== 1 || $employee->first()->is_suspended
                    || ! is_string($local->password) || $local->password === ''
                    || ! in_array(password_get_info($local->password)['algoName'], ['bcrypt', 'argon2i', 'argon2id'], true)) {
                    throw new TenantAccessDenied('existing_employee_requires_review', 409);
                }
                $email = strtolower(trim($local->email));

                // Only the central identity and membership may be written. Local
                // passwords, profile, salary, permissions and IDs stay intact.
                return DB::connection('platform')->transaction(function () use ($store, $local, $employee, $email, $apply) {
                    $central = PlatformUser::where('email', $email)->lockForUpdate()->first();
                    if ($central && ($central->is_super_admin || $central->status !== 'active'
                        || ! hash_equals($central->password, $local->password))) {
                        throw new TenantAccessDenied('central_employee_identity_requires_review', 409);
                    }
                    $membership = $central ? StoreMembership::where('platform_user_id', $central->id)
                        ->where('store_id', $store->id)->lockForUpdate()->first() : null;
                    $localClaim = StoreMembership::where('store_id', $store->id)->where('tenant_user_id', $local->id)->first();
                    if (($membership && ($membership->role !== 'employee' || $membership->status !== 'active'
                        || $membership->tenant_user_id !== $local->id))
                        || ($localClaim && (! $membership || $localClaim->id !== $membership->id))) {
                        throw new TenantAccessDenied('employee_membership_requires_review', 409);
                    }
                    $result = ['store_id' => $store->id, 'tenant_user_id' => $local->id,
                        'employee_id' => $employee->first()->id, 'email' => $email, 'role' => 'employee',
                        'action' => $membership ? 'already_linked' : 'link_employee', 'applied' => $apply,
                        'local_data_changed' => false, 'password_preserved' => true];
                    if (! $apply || $membership) {
                        return $result;
                    }
                    $central ??= PlatformUser::create(['email' => $email, 'name' => $local->name,
                        'password' => $local->password, 'status' => 'active', 'is_super_admin' => false]);
                    $membership = StoreMembership::create(['store_id' => $store->id, 'platform_user_id' => $central->id,
                        'tenant_user_id' => $local->id, 'role' => 'employee', 'status' => 'active']);
                    app(PlatformAudit::class)->record('identity.existing_employee_linked', $membership, null,
                        ['store_id' => $store->id, 'tenant_user_id' => $local->id, 'role' => 'employee']);

                    return $result;
                });
            });
        });
    }
}
