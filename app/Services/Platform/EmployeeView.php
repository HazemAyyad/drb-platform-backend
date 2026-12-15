<?php

namespace App\Services\Platform;

use App\Models\EmployeeDetail;
use App\Models\Platform\StoreMembership;
use App\Models\User;
use App\Tenancy\StoreResolver;
use App\Tenancy\TenantAccessDenied;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;

/** A delegation is bound to the current grant. It never issues a local Sanctum token. */
final class EmployeeView
{
    public static function entering(Request $request): bool
    {
        return $request->isMethod('POST') && preg_match(
            '~^api/(?:admin/impersonate-employee|employee/impersonate)/[1-9][0-9]{0,17}$~D', $request->path()
        );
    }

    public function start(User $actor, int $employeeId): array
    {
        $context = app(TenantContext::class);
        $target = $this->resolve($actor, $employeeId);
        $token = $context->token();
        app(PlatformAudit::class)->record('identity.employee_view', $context->membership(), null, [
            'store_id' => $token->store_id, 'employee_id' => $employeeId, 'tenant_user_id' => $target->id,
        ], $token->platform_user_id);

        return ['status' => 'success', 'employee_view' => $employeeId.'.'.$this->signature($employeeId, $target)];
    }

    public function apply(User $actor, string $selector, Request $request): User
    {
        if (self::entering($request) || ! preg_match('/^([1-9][0-9]{0,17})\.([a-f0-9]{64})$/D', $selector, $parts)) {
            throw new TenantAccessDenied('employee_view_invalid');
        }
        $target = $this->resolve($actor, (int) $parts[1]);
        if (! hash_equals($this->signature((int) $parts[1], $target), $parts[2])) {
            throw new TenantAccessDenied('employee_view_invalid');
        }

        return $target;
    }

    private function signature(int $id, User $target): string
    {
        $token = app(TenantContext::class)->token();

        return hash_hmac('sha256', implode('|', ['employee-view', $token->store_id, $token->id,
            $token->membership_version, $id, $target->id]), config('app.key'));
    }

    private function resolve(User $actor, int $employeeId): User
    {
        $context = app(TenantContext::class);
        if ($context->support() || ! ($actor->isFullAdmin() ||
            ($actor->type === 'employee' && $actor->hasEmployeePermission('Employee Impersonation')))) {
            throw new TenantAccessDenied('employee_view_forbidden');
        }
        $employee = EmployeeDetail::with('user')->find($employeeId);
        $target = $employee?->user;
        if (! $target || $target->type !== 'employee' || $target->is_blocked || $employee->is_suspended
            || $actor->is($target) || EmployeeAccountWorkspace::pending((int) $target->id)) {
            throw new TenantAccessDenied('employee_view_unavailable');
        }
        $membership = StoreMembership::where('store_id', $context->store()->id)
            ->where('tenant_user_id', $target->id)->where('role', 'employee')->first();
        if (! $membership) {
            throw new TenantAccessDenied('employee_view_unavailable');
        }
        app(StoreResolver::class)->requireMembership($membership);

        return $target;
    }
}
