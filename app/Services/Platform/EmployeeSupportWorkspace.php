<?php

namespace App\Services\Platform;

use App\Models\SupportConversation;
use App\Services\Support\SupportAccessService;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Http\Request;

/** Employee help desk only; customer-store and legacy inboxes stay separate. */
final class EmployeeSupportWorkspace
{
    public static function action(Request $request): ?string
    {
        $route = $request->method().' '.$request->path();
        if (preg_match('~^GET api/platform-employee-support/conversations(?:/[1-9][0-9]{0,17}|/unread-count)?$~D', $route)) {
            return 'employee_support_read';
        }
        if (preg_match('~^(?:POST api/platform-employee-support/conversations(?:/[1-9][0-9]{0,17}/(?:messages|read|typing|presence)|/[1-9][0-9]{0,17}/messages/[1-9][0-9]{0,17}/reaction)?|PUT api/platform-employee-support/conversations/[1-9][0-9]{0,17}/status)$~D', $route)) {
            return 'employee_support_write';
        }

        return null;
    }

    public static function upload(Request $request): bool
    {
        return $request->isMethod('post') && (bool) preg_match('~^api/platform-employee-support/conversations(?:/[1-9][0-9]{0,17}/messages)?$~D', $request->path());
    }

    public function authorize(Request $request): void
    {
        if (! config('platform.storefront_support_enabled')) {
            throw new TenantAccessDenied('employee_support_unavailable', 503);
        }
        if ($request->isMethod('post') && $request->path() === 'api/platform-employee-support/conversations') {
            app(EmployeeAttendanceWorkspace::class)->assertSelf($request);

            return;
        }
        $user = $request->user();
        $manager = app(SupportAccessService::class)->canManageEmployee($user);
        if (! $manager) {
            app(EmployeeAttendanceWorkspace::class)->assertSelf($request);
        }
        if (preg_match('~^api/platform-employee-support/conversations/([1-9][0-9]{0,17})(?:/|$)~D', $request->path(), $parts)) {
            $row = SupportConversation::where('source', SupportConversation::SOURCE_EMPLOYEE)->findOrFail((int) $parts[1]);
            if (! $manager && (int) $row->employee_id !== (int) $user->employee->id) {
                throw new TenantAccessDenied('employee_support_not_owned');
            }
        }
        if (str_ends_with($request->path(), '/status') && ! $manager) {
            throw new TenantAccessDenied('employee_support_management_required');
        }
    }
}
