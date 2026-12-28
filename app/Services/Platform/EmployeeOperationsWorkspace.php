<?php

namespace App\Services\Platform;

use App\Models\EmployeeOrder;
use App\Models\EmployeeReminderOccurrence;
use App\Models\EmployeeSuggestion;
use App\Models\EmployeeSubTask;
use App\Models\EmployeeTask;
use App\Models\EmployeeTaskOccurrence;
use App\Models\EmployeeTaskOccurrenceSubtask;
use App\Services\EmployeeTasks\EmployeeTaskAssigneeService;
use App\Tenancy\TenantAccessDenied;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Explicit operational surface; existing calculations/controllers stay authoritative. */
final class EmployeeOperationsWorkspace
{
    public const ROUTES = [
        'GET api/employee/reminders' => 'order_read',
        'GET api/employee/suggestions' => 'order_read',
        'POST api/employee/suggestions' => 'order_write',
        'GET api/admin/notifications' => 'inbox_read',
        'GET api/admin/notifications/unread-count' => 'inbox_read',
        'POST api/admin/notifications/mark-all-read' => 'inbox_write',
        'GET api/employee/performance' => 'order_read',
        'GET api/get/attendance/details' => 'order_read',
        'GET api/employee/attendance-corrections' => 'order_read',
        'POST api/employee/attendance-corrections' => 'order_write',
        'GET api/employee/notifications' => 'order_read',
        'GET api/employee/notifications/unread-count' => 'order_read',
        'POST api/employee/notifications/mark-all-read' => 'order_write',
        'GET api/employee/payroll/receipts/pending' => 'order_read',
        'GET api/employee/payroll/receipts' => 'order_read',
        'GET api/employee/signatures' => 'order_read',
        'POST api/employee/signatures' => 'order_write',
        'POST api/employee/task/start' => 'task_self',
        'POST api/employee/task/submit' => 'task_self',
        'POST api/show/employee/task' => 'task_read',
        'POST api/change/employee/task/to/completed' => 'task_complete',
        'POST api/employee/task/approve' => 'task_review',
        'POST api/employee/task/reject' => 'task_review',
        'POST api/employee/task/reopen' => 'task_review',
        'POST api/employee/task/timeline' => 'task_read',
        'POST api/change/sub/employee/task/to/completed' => 'sub_self',
        'POST api/change/sub/employee/occurrence/task/to/completed' => 'sub_occurrence_self',
        'POST api/change/sub/employee/task/to/pending' => 'sub_undo',
        'POST api/change/sub/employee/occurrence/task/to/pending' => 'sub_occurrence_undo',
        'POST api/change/sub/employee/task/to/rejected' => 'sub_review',
        'POST api/change/sub/employee/occurrence/task/to/rejected' => 'sub_occurrence_review',
        'POST api/admin/change/sub/employee/task/to/rejected' => 'sub_review',
        'POST api/admin/change/sub/employee/occurrence/task/to/rejected' => 'sub_occurrence_review',
        'GET api/employee/orders' => 'orders_read',
        'POST api/employee/add/loan/order' => 'order_write',
        'POST api/employee/add/overtime/order' => 'order_write',
        'GET api/employee/loan/orders' => 'admin_orders_read',
        'GET api/employee/overtime/orders' => 'admin_orders_read',
        'POST api/show/employee/loan/order' => 'admin_order_read',
        'POST api/show/employee/overtime/order' => 'admin_order_read',
        'POST api/approve/employee/loan/order' => 'admin_loan_write',
        'POST api/approve/employee/overtime/order' => 'admin_overtime_write',
        'POST api/reject/employee/order' => 'admin_order_write',
        'POST api/cancel/employee/loan/order' => 'admin_loan_write',
        'POST api/edit/employee/loan/order' => 'admin_loan_write',
        'POST api/employee/edit/employee/task/images' => 'task_self',
        'POST api/employee/edit/occurrence/task/images' => 'task_self',
        'POST api/employee/edit/employee/sub/task/images' => 'sub_self',
        'POST api/employee/edit/occurrence/sub/task/images' => 'sub_occurrence_self',
    ];

    public static function action(Request $request): ?string
    {
        if ($request->isMethod('PUT') && $request->path() === 'api/app/settings'
            && !array_diff(array_keys($request->all()), \App\Http\Controllers\API\AppSettingsController::PLATFORM_EDITABLE_FIELDS)
            && ($request->hasHeader('X-Operation-ID') || array_diff(array_keys($request->all()), ['employee_allowed_wifi_ssids']))) {
            return 'app_settings_write';
        }
        if (($notification = NotificationWorkspace::definition($request)) !== null) {
            return $notification ? 'notification_write' : 'notification_read';
        }
        if (($social = SocialWorkspace::definition($request)) !== null) {
            return $social ? 'social_write' : 'social_read';
        }
        if ($smart = SmartHomeWorkspace::definition($request)) {
            return $smart['write'] ? 'smart_home_write' : 'smart_home_read';
        }
        if($notes=NotesWorkspace::action($request)) { return $notes; }
        if ($general = GeneralDataWorkspace::action($request)) { return $general; }
        if ($business = BusinessWorkspace::action($request)) {
            return $business;
        }
        if ($finance = FinanceWorkspace::action($request)) {
            return $finance;
        }
        if ($maintenance = MaintenanceWorkspace::action($request)) {
            return $maintenance;
        }
        if (preg_match('~^(?:POST api/online-store/listings(?:/[1-9][0-9]{0,17}/(?:transition|media/initialize))?|PATCH api/online-store/listings/[1-9][0-9]{0,17}|PUT api/online-store/(?:listings/[1-9][0-9]{0,17}/media|categories/[1-9][0-9]{0,17}/listings))$~D', $request->method().' '.$request->path())) {
            return 'online_store_listing_write';
        }
        if ($reports = ReportsWorkspace::action($request)) {
            return $reports;
        }
        if ($checks = ChecksWorkspace::action($request)) {
            return $checks;
        }
        if ($purchases = PurchasesWorkspace::action($request)) {
            return $purchases;
        }
        if ($inventory = InventoryWorkspace::action($request)) {
            return $inventory;
        }
        if ($boxes = BoxesWorkspace::action($request)) {
            return $boxes;
        }
        if ($sales = SalesOperationsWorkspace::action($request)) {
            return $sales;
        }
        if (SalesReadWorkspace::matches($request)) {
            return 'sales_read';
        }
        $route = $request->method().' '.$request->path();
        if (isset(self::ROUTES[$route])) {
            return self::ROUTES[$route];
        }
        if ($action = EmployeeSupportWorkspace::action($request)) {
            return $action;
        }
        if (preg_match('~^POST api/employee/reminders/[1-9][0-9]{0,17}/(?:done|snooze)$~D', $route)) {
            return 'reminder_self';
        }
        if (preg_match('~^(?:PUT|DELETE) api/employee/suggestions/[1-9][0-9]{0,17}$~D', $route)) {
            return 'suggestion_self';
        }
        if ($definition = EmployeeManagementWorkspace::definition($request)) {
            return $definition['write'] ? 'management_write' : 'management_read';
        }
        if (preg_match('~^(?:POST api/admin/notifications/[1-9][0-9]{0,17}/read|DELETE api/admin/notifications/[1-9][0-9]{0,17})$~D', $route)) {
            return 'inbox_write';
        }
        if (preg_match('~^GET api/employee/payroll/receipts/[1-9][0-9]{0,17}$~D', $route)) {
            return 'order_read';
        }
        if (preg_match('~^(?:POST api/employee/payroll/receipts/[1-9][0-9]{0,17}/(?:acknowledge|dispute)|(?:PATCH|DELETE) api/employee/signatures/[1-9][0-9]{0,17}|POST api/employee/notifications/[1-9][0-9]{0,17}/read|DELETE api/employee/notifications/[1-9][0-9]{0,17})$~D', $route)) {
            return 'order_write';
        }

        return null;
    }

    public function handle(Request $request, Closure $next): mixed
    {
        $route = $request->method().' '.$request->path();
        $action = self::action($request);
        if ($action === null) {
            return $next($request);
        }
        $context = app(TenantContext::class);
        if ($context->support()) {
            throw new TenantAccessDenied('employee_operation_support_not_available');
        }
        $this->authorize($request, $action);
        if (str_ends_with($action, '_read')) {
            return $next($request);
        }
        if (! Schema::hasTable('employee_operation_requests')) {
            throw new TenantAccessDenied('employee_operations_not_ready', 503);
        }
        $files = Arr::flatten($request->allFiles());
        if (count($files) > 20 || array_sum(array_map(fn ($file) => $file->getSize(), $files)) > 209715200) {
            throw ValidationException::withMessages(['file' => 'عدد أو حجم المرفقات أكبر من المسموح.']);
        }
        $request->validate(['employee_notes' => ['nullable', 'string', 'max:10000']]);
        $id = strtolower((string) $request->header('X-Operation-ID'));
        if (! Str::isUuid($id)) {
            throw ValidationException::withMessages(['operation' => 'معرف العملية مطلوب.']);
        }
        $hash = hash('sha256', $route.'\n'.json_encode($this->canonical($request->all()), JSON_THROW_ON_ERROR));
        $user = $request->user();
        $committed = false;
        try {
            $result = DB::transaction(function () use ($request, $next, $id, $hash, $user, $action) {
                $table = DB::table('employee_operation_requests');
                $previous = (clone $table)->where('id', $id)->lockForUpdate()->first();
                if ($previous) {
                    if ((int) $previous->user_id !== (int) $user->id
                        || (int) $previous->employee_id !== (int) ($user->employee?->id ?? 0) || ! hash_equals($previous->request_hash, $hash)) {
                        throw new TenantAccessDenied('employee_operation_conflict', 409);
                    }

                    $saved = json_decode($previous->response_data, true, flags: JSON_THROW_ON_ERROR);
                    $createdResponse = ($saved['__platform_operation_response'] ?? null) === 1;

                    return response()->json($createdResponse ? $saved['payload'] : $saved, $createdResponse ? $saved['status_code'] : 200)
                        ->header('X-Operation-ID', $id);
                }
                $identity = app(EmployeeAccountWorkspace::class)->plan($request);
                $response = $next($request);
                $data = json_decode($response->getContent(), true);
                $successfulPayload = $action === 'online_store_listing_write'
                    ? is_array($data['data'] ?? null)
                    : ($data['status'] ?? null) === 'success';
                if (! in_array($response->getStatusCode(), [200, 201, 202], true) || ! $successfulPayload) {
                    if (is_array($data)) {
                        unset($data['error']);
                        if (preg_match('~SQLSTATE|Connection:|(?:[A-Z]:[\\\\/])|/home/|password=~i', (string) ($data['message'] ?? ''))) {
                            $data['message'] = 'تعذر تنفيذ العملية.';
                        }
                        $response = response()->json($data, $response->getStatusCode());
                    }
                    throw new HttpResponseException($response);
                }
                $stored = $response->getStatusCode() !== 200
                    ? ['__platform_operation_response' => 1, 'status_code' => $response->getStatusCode(), 'payload' => $data] : $data;
                $table->insert(['id' => $id, 'user_id' => $user->id, 'employee_id' => $user->employee?->id, 'request_hash' => $hash,
                    'response_data' => json_encode($stored, JSON_THROW_ON_ERROR), 'created_at' => now()]);
                app(EmployeeAccountWorkspace::class)->record($identity, $data, $id);

                return $response->header('X-Operation-ID', $id);
            });
            $committed = true;
            try {
                app(EmployeeAccountWorkspace::class)->applyPending($id);
            } catch (TenantAccessDenied $error) {
                throw $error;
            } catch (\Throwable) {
                throw new HttpResponseException(response()->json(['status' => 'error', 'code' => 'employee_identity_sync_pending',
                    'message' => 'تعذر إكمال تحديث الحساب الآن. أعد المحاولة.'], 503));
            }

            return $result;
        } finally {
            app(EmployeePrivateMedia::class)->finish($committed);
        }
    }

    private function authorize(Request $request, string $action): void
    {
        if ($action === 'online_store_listing_write') {
            if ($request->user()?->type !== 'admin') {
                throw new TenantAccessDenied('online_store_listing_permission_required');
            }

            return;
        }
        if ($action === 'app_settings_write') {
            app(EmployeeAttendanceWorkspace::class)->assertAdmin($request);
            return;
        }
        if (in_array($action, ['notification_read', 'notification_write'], true)) {
            app(NotificationWorkspace::class)->authorize($request);
            return;
        }
        if (in_array($action, ['social_read', 'social_write'], true)) {
            app(SocialWorkspace::class)->authorize($request);
            return;
        }
        if (in_array($action, ['smart_home_read', 'smart_home_write'], true)) {
            app(SmartHomeWorkspace::class)->authorize($request);
            return;
        }
        if(in_array($action,['notes_read','notes_write'],true)) { app(NotesWorkspace::class)->authorize($request); return; }
        if (in_array($action, ['general_data_read','general_data_write'],true)) {
            app(GeneralDataWorkspace::class)->authorize($request);
            return;
        }
        if (in_array($action, ['business_read', 'business_write'], true)) {
            app(BusinessWorkspace::class)->authorize($request);

            return;
        }
        if (in_array($action, ['finance_read', 'finance_write'], true)) {
            app(FinanceWorkspace::class)->authorize($request);

            return;
        }
        if (in_array($action, ['maintenance_read', 'maintenance_write'], true)) {
            app(MaintenanceWorkspace::class)->authorize($request);

            return;
        }
        if (in_array($action, ['reports_read', 'reports_write'], true)) {
            app(ReportsWorkspace::class)->authorize($request);

            return;
        }
        if (in_array($action, ['checks_read', 'checks_write'], true)) {
            app(ChecksWorkspace::class)->authorize($request);

            return;
        }
        if (in_array($action, ['purchases_read', 'purchases_write'], true)) {
            app(PurchasesWorkspace::class)->authorize($request);

            return;
        }
        if (in_array($action, ['inventory_read', 'inventory_write'], true)) {
            app(InventoryWorkspace::class)->authorize($request);

            return;
        }
        if (in_array($action, ['boxes_read', 'boxes_write'], true)) {
            app(BoxesWorkspace::class)->authorize($request);

            return;
        }
        if (in_array($action, ['sales_read', 'sales_write'], true)) {
            app(SalesReadWorkspace::class)->authorize($request);

            return;
        }
        $user = $request->user();
        if (str_starts_with($action, 'employee_support_')) {
            app(EmployeeSupportWorkspace::class)->authorize($request);

            return;
        }
        if (in_array($action, ['reminder_self', 'suggestion_self'], true)) {
            app(EmployeeAttendanceWorkspace::class)->assertSelf($request);
            preg_match('~/([1-9][0-9]{0,17})(?:/(?:done|snooze))?$~D', $request->path(), $parts);
            $record = $action === 'reminder_self' ? EmployeeReminderOccurrence::findOrFail((int) $parts[1])
                : EmployeeSuggestion::findOrFail((int) $parts[1]);
            if ((int) $record->employee_id !== (int) $user->employee->id) {
                throw new TenantAccessDenied('employee_record_not_owned');
            }

            return;
        }
        if (str_starts_with($action, 'management_')) {
            app(EmployeeManagementWorkspace::class)->authorize($request);

            return;
        }
        if (str_starts_with($action, 'inbox_')) {
            if ($user->type !== 'admin') {
                throw new TenantAccessDenied('admin_inbox_required');
            }

            return;
        }
        if (str_starts_with($action, 'admin_')) {
            $manager = $user->type === 'admin' || $user->employee?->permissions()
                ->whereHas('permission', fn ($query) => $query->where('name_en', 'Employees Orders Manage'))->exists();
            if (! $manager) {
                throw new TenantAccessDenied('employee_orders_management_required');
            }
            if ($action !== 'admin_orders_read') {
                $request->validate(['employee_order_id' => ['required', 'integer', 'exists:employee_orders,id']]);
                $order = EmployeeOrder::findOrFail($request->integer('employee_order_id'));
                $type = str_contains($action, '_loan_') ? 'loan' : (str_contains($action, '_overtime_') ? 'overtime' : null);
                if ($type && $order->type !== $type) {
                    throw ValidationException::withMessages(['employee_order_id' => 'نوع الطلب غير مطابق.']);
                }
            }

            return;
        }
        if (str_starts_with($action, 'order')) {
            app(EmployeeAttendanceWorkspace::class)->assertSelf(
                $request,
                allowAdminEmployeeView: $request->isMethod('POST') && $request->path() === 'api/employee/add/loan/order',
            );

            return;
        }
        foreach (['user_id', 'userId', 'UserId', 'employee_id', 'employeeId', 'tenant_user_id'] as $key) {
            if ($request->exists($key)) {
                throw new TenantAccessDenied('employee_selector_forbidden');
            }
        }
        $manager = $user->type === 'admin' || $user->employee?->permissions()
            ->whereHas('permission', fn ($query) => $query->where('name_en', 'Employee Tasks'))->exists();
        $review = str_ends_with($action, 'review');
        if ($review && ! $manager) {
            throw new TenantAccessDenied('employee_task_review_required');
        }
        $task = null;
        $occurrence = null;
        if (str_starts_with($action, 'sub')) {
            $subtable = str_contains($action, 'occurrence') ? 'employee_task_occurrence_subtasks' : 'sub_employee_tasks';
            $request->validate(['sub_task_id' => ['required', 'integer', 'min:1', 'exists:'.$subtable.',id']]);
            if (str_contains($action, 'occurrence')) {
                $occurrence = EmployeeTaskOccurrenceSubtask::findOrFail($request->integer('sub_task_id'))->occurrence;
            } else {
                $task = EmployeeSubTask::findOrFail($request->integer('sub_task_id'))->employeeTask;
            }
        } else {
            $request->validate(['employee_task_id' => ['nullable', 'integer', 'min:1', 'exists:employee_tasks,id'], 'occurrence_id' => ['nullable', 'integer', 'min:1', 'exists:employee_task_occurrences,id']]);
            if ($request->filled('occurrence_id')) {
                $occurrence = EmployeeTaskOccurrence::findOrFail($request->integer('occurrence_id'));
            }
            if ($request->filled('employee_task_id')) {
                $task = EmployeeTask::findOrFail($request->integer('employee_task_id'));
            }
            if ($task && $occurrence && (int) $occurrence->legacy_task_id !== (int) $task->id) {
                throw ValidationException::withMessages(['occurrence_id' => 'المهمة لا تطابق النسخة المطلوبة.']);
            }
        }
        if (! $task && ! $occurrence) {
            throw ValidationException::withMessages(['employee_task_id' => 'المهمة مطلوبة.']);
        }
        if ($manager && $action !== 'task_self' && ! str_ends_with($action, '_self')) {
            return;
        }
        $employeeId = (int) ($user->employee?->id ?? 0);
        $assignees = app(EmployeeTaskAssigneeService::class);
        if ($employeeId < 1 || ($task && ! $assignees->isAssignee($task, $employeeId))
            || ($occurrence && ! $assignees->canAccessOccurrence($occurrence, $employeeId))) {
            throw new TenantAccessDenied('employee_task_not_assigned');
        }
    }

    private function canonical(mixed $value): mixed
    {
        if ($value instanceof UploadedFile) {
            if (! $value->isValid()) {
                throw ValidationException::withMessages(['file' => 'تعذر قراءة المرفق.']);
            }

            return ['sha256' => hash_file('sha256', $value->getPathname()), 'size' => $value->getSize(), 'mime' => $value->getMimeType()];
        }
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as $key => $item) {
            $value[$key] = $this->canonical($item);
        }

        return $value;
    }
}
