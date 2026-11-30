<?php

namespace App\Services;

use App\Models\AdminDeviceToken;
use App\Models\AdminNotification;
use App\Models\EmployeeDetail;
use App\Models\EmployeeOrder;
use App\Models\EmployeeSubTask;
use App\Models\EmployeeTask;
use App\Models\EmployeeTaskOccurrence;
use App\Models\EmployeeTaskOccurrenceSubtask;
use App\Models\IncomingCheck;
use App\Models\NotificationDeliveryAttempt;
use App\Models\OutgoingCheck;
use App\Models\StockImageExport;
use App\Models\Store\StoreSalesOrder;
use App\Models\User;
use App\Support\EmployeePendingTasksForToday;
use App\Support\ProfileImageUrl;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Log;

class AdminNotificationService
{
    public function __construct(
        protected FirebaseService $firebaseService,
        protected NotificationControlService $notificationControl
    ) {}

    public const TYPE_EMPLOYEE_LOGIN = 'employee_login';

    public const TYPE_EMPLOYEE_LOGOUT = 'employee_logout';

    public const TYPE_EMPLOYEE_TASK_COMPLETED = 'employee_task_completed';

    public const TYPE_EMPLOYEE_TASK_SUBMITTED = 'employee_task_submitted';

    public const TYPE_EMPLOYEE_SUBTASK_COMPLETED = 'employee_subtask_completed';

    public const TYPE_EMPLOYEE_LOGOUT_PENDING_TASKS = 'employee_logout_pending_tasks';

    public const TYPE_CHECK_DUE_REMINDER = 'check_due_reminder';

    public const TYPE_CHECK_CASHED = 'check_cashed';

    public const TYPE_CHECK_RETURNED = 'check_returned';

    public const TYPE_MAIN_BOX_MOVEMENT = 'main_box_movement';

    public const TYPE_SALES_DAILY_CLOSING_REQUEST = 'sales_daily_closing_request';

    public const TYPE_SALES_CANCELLATION_REQUEST = 'sales_cancellation_request';

    public const TYPE_SALES_DAILY_REOPEN_REQUEST = 'sales_daily_reopen_request';

    public const TYPE_SALES_DAILY_EXTERNAL_SALE = 'sales_daily_external_sale';

    public const TYPE_SALES_DAILY_PREVIOUS_DAY_OPEN = 'sales_daily_previous_day_open';

    public const TYPE_MAINTENANCE_DAILY_CLOSING_REQUEST = 'maintenance_daily_closing_request';

    public const TYPE_MAINTENANCE_DAILY_PREVIOUS_DAY_OPEN = 'maintenance_daily_previous_day_open';

    public const TYPE_SUSPENDED_INSTANT_SALE_CREATED = 'suspended_instant_sale_created';

    public const TYPE_SUSPENDED_INSTANT_SALE_COMPLETED = 'suspended_instant_sale_completed';

    public const TYPE_ATTENDANCE_AUTO_CHECKOUT = 'attendance_auto_checkout';

    public const TYPE_ATTENDANCE_ABSENT_REMINDER = 'attendance_absent_reminder';

    public const TYPE_ATTENDANCE_OVERTIME_REQUEST = 'attendance_overtime_request';

    public const TYPE_EMPLOYEE_LOAN_REQUEST = 'employee_loan_request';

    public const TYPE_STORE_USER_REGISTERED = 'store_user_registered';

    public const TYPE_STORE_ORDER_CREATED = 'store_order_created';

    public const TYPE_STORE_ORDER_CANCELED = 'store_order_canceled';

    public const TYPE_STORE_CUSTOMER_ORDER_STATUS = 'store_customer_order_status';

    public const TYPE_STORE_MARKETING_PROMOTION = 'store_marketing_promotion';

    public const TYPE_STORE_POPUP_CAMPAIGN = 'store_popup_campaign';

    public const TYPE_STORE_BROADCAST = 'store_broadcast';

    public const TYPE_STORE_SUPPORT_MESSAGE = 'store_support_message';

    public const TYPE_ONLINE_STORE_LOW_STOCK = 'online_store_low_stock';

    public const TYPE_SUPPORT_MESSAGE = 'support_message';

    public const TYPE_NEGATIVE_INSTANT_SALE_STOCK = 'negative_instant_sale_stock';

    public const TYPE_NEGATIVE_SALES_ORDER_STOCK = 'negative_sales_order_stock';

    public const TYPE_APP_DEVELOPMENT_TASK = 'app_development_task';

    public const TYPE_PASSWORD_RESET_OTP = 'password_reset_otp';

    public const TYPE_NOTE_SHARED = 'note_shared';

    public const TYPE_NOTE_REMINDER = 'note_reminder';

    public const TYPE_STOCK_IMAGES_EXPORT_READY = 'stock_images_export_ready';

    public const TYPE_EMPLOYEE_POINTS_CHANGED = 'employee_points_changed';

    public const TYPE_EMPLOYEE_REWARD_EARNED = 'employee_reward_earned';

    public const TYPE_GOAL_DAILY_SUMMARY = 'goal_daily_summary';

    public const TYPE_GOAL_NO_PROGRESS = 'goal_no_progress';

    public const TYPE_SALARY_RECEIPT_RECEIVED = 'salary_receipt_received';

    public const TYPE_SALARY_RECEIPT_DISPUTED = 'salary_receipt_disputed';

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(
        string $type,
        string $title,
        string $body,
        array $data = [],
        ?int $employeeId = null,
        ?string $relatedType = null,
        ?int $relatedId = null,
        bool $sendPush = true,
        ?int $recipientUserId = null
    ): AdminNotification {
        $policy = $this->notificationControl->policyFor($type);
        $rendered = $this->notificationControl->render($type, $title, $body, $data);
        $title = $rendered['title'];
        $body = $rendered['body'];
        if ($policy && ! $policy->show_on_lock_screen) {
            $data['notification_safe_title'] = 'DoctorBike';
            $data['notification_safe_body'] = $rendered['lock_screen'] ?: 'لديك إشعار جديد';
        }
        $inCooldown = $policy && $policy->cooldown_seconds > 0 && AdminNotification::query()
            ->where('type', $type)
            ->when($recipientUserId !== null, fn ($query) => $query->where('recipient_user_id', $recipientUserId))
            ->when($recipientUserId === null, fn ($query) => $query->whereNull('recipient_user_id'))
            ->where('created_at', '>=', now()->subSeconds($policy->cooldown_seconds))
            ->exists();

        if ($policy && (! $policy->is_enabled || ! $policy->in_app_enabled || $inCooldown)) {
            $data['_in_app_hidden'] = '1';
        }

        $notification = AdminNotification::create([
            'type' => $type,
            'title' => $title,
            'body' => $body,
            'employee_id' => $employeeId,
            'recipient_user_id' => $recipientUserId,
            'related_type' => $relatedType,
            'related_id' => $relatedId,
            'data' => $data,
            'is_read' => false,
        ]);

        if ($policy && ! $this->notificationControl->pushAllowedNow($policy)) {
            $sendPush = false;
        }

        if ($inCooldown) {
            $sendPush = false;
        }

        if ($sendPush) {
            $this->pushToAdminDevices($notification);
        }

        return $notification;
    }

    public function notifyEmployeeLogin(
        EmployeeDetail $employee,
        ?int $attendanceId = null,
        string $source = 'qr',
        ?string $loginTime = null
    ): AdminNotification {
        return $this->withArabicLocale(function () use ($employee, $attendanceId, $source, $loginTime) {
            return $this->notifyEmployeeLoginLocalized($employee, $attendanceId, $source, $loginTime);
        });
    }

    protected function notifyEmployeeLoginLocalized(
        EmployeeDetail $employee,
        ?int $attendanceId,
        string $source,
        ?string $loginTime
    ): AdminNotification {
        $employee->loadMissing('user');
        $name = $employee->user->name ?? __('messages.employee_default_name');
        $time = $this->formatNotificationTime($loginTime);
        $sourceLabel = $this->attendanceSourceLabel($source);

        $data = [
            'employee_id' => (string) $employee->id,
            'employee_name' => $name,
            'login_time' => $time,
            'attendance_id' => $attendanceId !== null ? (string) $attendanceId : '',
            'source' => $source,
        ];

        return $this->create(
            self::TYPE_EMPLOYEE_LOGIN,
            __('messages.admin_notify_login_title'),
            __('messages.admin_notify_login_body', [
                'employee' => $name,
                'source' => $sourceLabel,
                'time' => $time,
            ]),
            $data,
            $employee->id,
            $attendanceId !== null ? 'employee_attendance' : null,
            $attendanceId,
            true
        );
    }

    public function notifyEmployeeLogout(
        EmployeeDetail $employee,
        ?int $attendanceId,
        ?string $logoutTime = null,
        string $source = 'qr',
        bool $isReverseCheckout = false
    ): AdminNotification {
        return $this->withArabicLocale(function () use ($employee, $attendanceId, $logoutTime, $source, $isReverseCheckout) {
            return $this->notifyEmployeeLogoutLocalized(
                $employee,
                $attendanceId,
                $logoutTime,
                $source,
                $isReverseCheckout
            );
        });
    }

    protected function notifyEmployeeLogoutLocalized(
        EmployeeDetail $employee,
        ?int $attendanceId,
        ?string $logoutTime,
        string $source,
        bool $isReverseCheckout
    ): AdminNotification {
        $employee->loadMissing('user');
        $name = $employee->user->name ?? __('messages.employee_default_name');
        $time = $this->formatNotificationTime($logoutTime);
        $sourceLabel = $this->attendanceSourceLabel($source);
        $reverseLabel = $isReverseCheckout
            ? __('messages.admin_notify_reverse_checkout_suffix')
            : '';

        $data = [
            'employee_id' => (string) $employee->id,
            'employee_name' => $name,
            'logout_time' => $time,
            'attendance_id' => $attendanceId !== null ? (string) $attendanceId : '',
            'source' => $source,
            'is_reverse_checkout' => $isReverseCheckout ? '1' : '0',
        ];

        return $this->create(
            self::TYPE_EMPLOYEE_LOGOUT,
            __('messages.admin_notify_logout_title'),
            __('messages.admin_notify_logout_body', [
                'employee' => $name,
                'source' => $sourceLabel,
                'time' => $time,
                'reverse' => $reverseLabel,
            ]),
            $data,
            $employee->id,
            $attendanceId !== null ? 'employee_attendance' : null,
            $attendanceId,
            true
        );
    }

    /**
     * @param  list<array{employee_id: int, employee_name: string}>  $closedEmployees
     */
    public function notifyAutoCheckoutSummary(string $workDate, array $closedEmployees): ?AdminNotification
    {
        if ($closedEmployees === []) {
            return null;
        }

        return $this->withArabicLocale(function () use ($workDate, $closedEmployees) {
            $names = collect($closedEmployees)->pluck('employee_name')->implode('، ');
            $count = count($closedEmployees);
            $dateLabel = Carbon::parse($workDate, \App\Support\StoreTimezone::name(EmployeePendingTasksForToday::TIMEZONE))
                ->locale('ar')
                ->translatedFormat('l j F Y');

            return $this->create(
                self::TYPE_ATTENDANCE_AUTO_CHECKOUT,
                __('messages.admin_notify_auto_checkout_title'),
                __('messages.admin_notify_auto_checkout_body', [
                    'count' => (string) $count,
                    'names' => $names,
                    'date' => $dateLabel,
                ]),
                [
                    'work_date' => $workDate,
                    'employee_count' => (string) $count,
                    'employees' => $closedEmployees,
                ],
                null,
                'attendance_auto_checkout',
                null,
                true
            );
        });
    }

    /**
     * @param  list<array{employee_id: int, employee_name: string}>  $absentEmployees
     */
    public function notifyAbsentEmployeesReminder(
        string $workDate,
        array $absentEmployees,
        bool $force = false
    ): ?AdminNotification {
        if ($absentEmployees === [] || (! $force && $this->hasAbsentReminderForDate($workDate))) {
            return null;
        }

        return $this->withArabicLocale(function () use ($workDate, $absentEmployees) {
            $names = collect($absentEmployees)->pluck('employee_name')->implode('، ');
            $count = count($absentEmployees);
            $timeLabel = now(\App\Support\StoreTimezone::name(EmployeePendingTasksForToday::TIMEZONE))
                ->locale('ar')
                ->translatedFormat('g:i a');

            return $this->create(
                self::TYPE_ATTENDANCE_ABSENT_REMINDER,
                __('messages.admin_notify_absent_title'),
                __('messages.admin_notify_absent_body', [
                    'count' => (string) $count,
                    'names' => $names,
                    'time' => $timeLabel,
                ]),
                [
                    'work_date' => $workDate,
                    'employee_count' => (string) $count,
                    'employees' => $absentEmployees,
                    'checked_at' => now(\App\Support\StoreTimezone::name(EmployeePendingTasksForToday::TIMEZONE))->toIso8601String(),
                ],
                null,
                'attendance_absent_reminder',
                null,
                true
            );
        });
    }

    public function notifyAttendanceOvertimePending(
        EmployeeDetail $employee,
        \App\Models\EmployeeAttendanceOvertimeRequest $request
    ): AdminNotification {
        return $this->withArabicLocale(function () use ($employee, $request) {
            $employee->loadMissing('user');
            $name = $employee->user->name ?? __('messages.employee_default_name');
            $minutes = (int) $request->requested_minutes;
            $duration = $this->formatArabicDuration($minutes);
            $date = $request->work_date?->toDateString() ?? '';

            return $this->create(
                self::TYPE_ATTENDANCE_OVERTIME_REQUEST,
                __('messages.admin_notify_attendance_overtime_title'),
                __('messages.admin_notify_attendance_overtime_body', [
                    'employee' => $name,
                    'duration' => $duration,
                    'date' => $date,
                ]),
                [
                    'request_id' => (string) $request->id,
                    'employee_id' => (string) $employee->id,
                    'employee_name' => $name,
                    'work_date' => $date,
                    'requested_minutes' => (string) $minutes,
                    'checkout_source' => (string) ($request->checkout_source ?? ''),
                ],
                $employee->id,
                'attendance_overtime_request',
                (int) $request->id,
                true
            );
        });
    }

    private function formatArabicDuration(int $totalMinutes): string
    {
        $totalMinutes = max(0, $totalMinutes);
        $hours = intdiv($totalMinutes, 60);
        $minutes = $totalMinutes % 60;

        $parts = [];
        if ($hours > 0) {
            $parts[] = match ($hours) {
                1 => 'ساعة واحدة',
                2 => 'ساعتان',
                default => $hours.' ساعات',
            };
        }
        if ($minutes > 0 || $parts === []) {
            $parts[] = match ($minutes) {
                1 => 'دقيقة واحدة',
                2 => 'دقيقتان',
                default => $minutes.' دقيقة',
            };
        }

        return implode(' و', $parts);
    }

    public function notifyEmployeeLoanRequest(EmployeeOrder $order): AdminNotification
    {
        return $this->withArabicLocale(function () use ($order) {
            $order->loadMissing('employee.user');
            $employee = $order->employee;
            $name = $employee?->user?->name ?? __('messages.employee_default_name');
            $amount = number_format((float) ($order->loan_value ?? 0), 2, '.', '');

            return $this->create(
                self::TYPE_EMPLOYEE_LOAN_REQUEST,
                'طلب سلفة جديد',
                "الموظف {$name} طلب سلفة بقيمة {$amount}",
                [
                    'employee_order_id' => (string) $order->id,
                    'employee_id' => (string) ($employee?->id ?? ''),
                    'employee_name' => $name,
                    'loan_value' => $amount,
                    'status' => (string) ($order->status ?? 'pending'),
                    'requested_at' => optional($order->created_at)->toIso8601String() ?? now()->toIso8601String(),
                ],
                $employee?->id,
                'employee_order',
                (int) $order->id,
                true
            );
        });
    }

    public function notifyStoreUserRegistered(\Illuminate\Foundation\Auth\User $user): AdminNotification
    {
        return $this->withArabicLocale(function () use ($user) {
            $name = $user->name ?: $user->email;
            $email = (string) $user->email;
            $phone = (string) ($user->phone ?? '');

            return $this->create(
                self::TYPE_STORE_USER_REGISTERED,
                __('messages.admin_notify_store_user_registered_title'),
                __('messages.admin_notify_store_user_registered_body', [
                    'user' => $name,
                    'email' => $email,
                    'phone' => $phone,
                ]),
                [
                    'user_id' => (string) $user->id,
                    'user_name' => (string) $name,
                    'email' => $email,
                    'phone' => $phone,
                    'registered_at' => now()->toIso8601String(),
                    'source' => 'store',
                ],
                null,
                'store_user',
                (int) $user->id,
                true
            );
        });
    }

    public function notifyStoreOrderCreated(StoreSalesOrder $order): AdminNotification
    {
        return $this->withArabicLocale(function () use ($order) {
            $serial = (string) ($order->serial_number ?: $order->id);
            $customer = (string) ($order->customer_name ?: __('messages.sales_order_unknown_customer'));
            $phone = (string) ($order->customer_phone ?? '');
            $city = (string) ($order->shiply_city_name ?? '');
            $total = number_format((float) ($order->total ?? 0), 2);
            $customerImageUrl = $this->storeOrderCustomerImageUrl($order);

            return $this->create(
                self::TYPE_STORE_ORDER_CREATED,
                __('messages.admin_notify_store_order_created_title', [
                    'serial' => $serial,
                ]),
                __('messages.admin_notify_store_order_created_body', [
                    'serial' => $serial,
                    'customer' => $customer,
                    'phone' => $phone,
                    'city' => $city,
                    'total' => $total,
                ]),
                [
                    'order_id' => (string) $order->id,
                    'serial' => $serial,
                    'customer_name' => $customer,
                    'customer_image_url' => $customerImageUrl ?? '',
                    'phone' => $phone,
                    'city' => $city,
                    'total' => $total,
                    'source' => 'store',
                    'created_at' => now()->toIso8601String(),
                ],
                null,
                'store_order',
                (int) $order->id,
                true
            );
        });
    }

    public function notifyStoreOrderCanceled(StoreSalesOrder $order): AdminNotification
    {
        return $this->withArabicLocale(function () use ($order) {
            $serial = (string) ($order->serial_number ?: $order->id);
            $customer = (string) ($order->customer_name ?: __('messages.sales_order_unknown_customer'));
            $phone = (string) ($order->customer_phone ?? '');
            $customerImageUrl = $this->storeOrderCustomerImageUrl($order);

            return $this->create(
                self::TYPE_STORE_ORDER_CANCELED,
                'إلغاء طلب متجر #'.$serial,
                'تم إلغاء طلب المتجر #'.$serial.' للزبون '.$customer.($phone !== '' ? ' - '.$phone : ''),
                [
                    'order_id' => (string) $order->id,
                    'serial' => $serial,
                    'customer_name' => $customer,
                    'customer_image_url' => $customerImageUrl ?? '',
                    'phone' => $phone,
                    'source' => 'store',
                    'status' => 'canceled',
                    'canceled_at' => now()->toIso8601String(),
                ],
                null,
                'store_order',
                (int) $order->id,
                true
            );
        });
    }

    private function storeOrderCustomerImageUrl(StoreSalesOrder $order): ?string
    {
        $originUserId = (int) ($order->origin_user_id ?? 0);
        if ($originUserId <= 0) {
            return null;
        }

        $path = User::query()->whereKey($originUserId)->value('profile_image_path');

        return ProfileImageUrl::resolve(is_string($path) ? $path : null);
    }

    public function notifyPasswordResetOtp(\App\Models\User $user, string $code): AdminNotification
    {
        return $this->withArabicLocale(function () use ($user, $code) {
            $name = (string) ($user->name ?: $user->email);
            $email = (string) $user->email;

            return $this->create(
                self::TYPE_PASSWORD_RESET_OTP,
                __('messages.admin_notify_password_reset_otp_title'),
                __('messages.admin_notify_password_reset_otp_body', [
                    'user' => $name,
                    'email' => $email,
                    'code' => $code,
                ]),
                [
                    'user_id' => (string) $user->id,
                    'user_name' => $name,
                    'email' => $email,
                    'otp' => $code,
                    'requested_at' => now()->toIso8601String(),
                ],
                null,
                'password_reset_code',
                null,
                true
            );
        });
    }

    public function notifyStockImagesExportReady(StockImageExport $export): AdminNotification
    {
        return $this->withArabicLocale(function () use ($export) {
            $downloadUrl = url('/api/products/images-zip-exports/'.$export->id.'/download');
            $fileSize = $this->humanFileSize((int) ($export->file_size ?? 0));
            $imagesAdded = number_format((int) ($export->images_added ?? 0));

            return $this->create(
                self::TYPE_STOCK_IMAGES_EXPORT_READY,
                'تصدير صور المخزون جاهز للتحميل',
                "تم تجهيز ملف صور المخزون بنجاح ({$imagesAdded} صورة، الحجم {$fileSize}). يمكنك فتح شاشة عمليات صور المخزون وتحميل الملف الآن.",
                [
                    'export_id' => (string) $export->id,
                    'download_url' => $downloadUrl,
                    'file_name' => (string) ($export->file_name ?? ''),
                    'file_size' => (string) ($export->file_size ?? 0),
                    'file_size_human' => $fileSize,
                    'images_added' => (string) ($export->images_added ?? 0),
                    'completed_at' => optional($export->completed_at)->toIso8601String() ?? now()->toIso8601String(),
                ],
                null,
                'stock_image_export',
                (int) $export->id,
                true
            );
        });
    }

    public function notifyTaskCompleted(EmployeeDetail $employee, EmployeeTask $task): AdminNotification
    {
        $employee->loadMissing('user');
        $name = $employee->user->name ?? 'Employee';
        $taskTitle = $task->name ?? 'Task';
        $completedAt = now()->toIso8601String();

        $data = [
            'employee_id' => (string) $employee->id,
            'employee_name' => $name,
            'task_id' => (string) $task->id,
            'task_title' => $taskTitle,
            'completed_at' => $completedAt,
        ];

        return $this->create(
            self::TYPE_EMPLOYEE_TASK_COMPLETED,
            'Task Completed',
            "{$name} completed task: {$taskTitle}.",
            $data,
            $employee->id,
            'employee_task',
            $task->id,
            true
        );
    }

    /**
     * Employee finished a task and submitted it for admin review (legacy row).
     */
    public function notifyTaskSubmittedForReview(EmployeeDetail $employee, EmployeeTask $task): AdminNotification
    {
        return $this->notifyTaskSubmitted(
            $employee,
            $task->name ?? 'Task',
            (int) $task->id,
            null
        );
    }

    /**
     * Employee finished an occurrence (v2) and submitted for review.
     */
    public function notifyOccurrenceSubmittedForReview(
        EmployeeDetail $employee,
        EmployeeTaskOccurrence $occurrence
    ): AdminNotification {
        return $this->notifyTaskSubmitted(
            $employee,
            $occurrence->name ?? 'Task',
            (int) ($occurrence->legacy_task_id ?? $occurrence->id),
            (int) $occurrence->id
        );
    }

    public function notifyTaskSubmitted(
        EmployeeDetail $employee,
        string $taskTitle,
        int $taskId,
        ?int $occurrenceId = null
    ): AdminNotification {
        $employee->loadMissing('user');
        $name = $employee->user->name ?? 'Employee';
        $submittedAt = now()->toIso8601String();

        $data = [
            'employee_id' => (string) $employee->id,
            'employee_name' => $name,
            'task_id' => (string) $taskId,
            'task_title' => $taskTitle,
            'occurrence_id' => $occurrenceId !== null ? (string) $occurrenceId : '',
            'status' => 'waiting_review',
            'submitted_at' => $submittedAt,
        ];

        return $this->create(
            self::TYPE_EMPLOYEE_TASK_SUBMITTED,
            __('messages.admin_notify_task_submitted_title'),
            __('messages.admin_notify_task_submitted_body', [
                'employee' => $name,
                'task' => $taskTitle,
            ]),
            $data,
            $employee->id,
            $occurrenceId !== null ? 'employee_task_occurrence' : 'employee_task',
            $occurrenceId ?? $taskId,
            true
        );
    }

    public function notifyLegacySubtaskCompleted(
        EmployeeDetail $employee,
        EmployeeSubTask $subTask
    ): AdminNotification {
        $subTask->loadMissing('employeeTask');
        $task = $subTask->employeeTask;
        $taskTitle = $task?->name ?? 'Task';
        $taskId = (int) ($task?->id ?? 0);
        $subTitle = $subTask->name ?? 'Subtask';
        $progress = $this->legacySubtaskProgress($task);

        return $this->notifySubtaskCompleted(
            $employee,
            $subTitle,
            $taskTitle,
            $taskId,
            null,
            (int) $subTask->id,
            $progress
        );
    }

    public function notifyOccurrenceSubtaskCompleted(
        EmployeeDetail $employee,
        EmployeeTaskOccurrenceSubtask $subTask
    ): AdminNotification {
        $subTask->loadMissing('occurrence');
        $occurrence = $subTask->occurrence;
        $taskTitle = $occurrence?->name ?? 'Task';
        $taskId = (int) ($occurrence?->legacy_task_id ?? $occurrence?->id ?? 0);
        $occurrenceId = $occurrence ? (int) $occurrence->id : null;
        $subTitle = $subTask->name ?? 'Subtask';
        $progress = $occurrence ? $this->occurrenceSubtaskProgress($occurrence) : null;

        return $this->notifySubtaskCompleted(
            $employee,
            $subTitle,
            $taskTitle,
            $taskId,
            $occurrenceId,
            (int) $subTask->id,
            $progress
        );
    }

    /**
     * @param  array{done: int, total: int}|null  $progress
     */
    public function notifySubtaskCompleted(
        EmployeeDetail $employee,
        string $subtaskTitle,
        string $taskTitle,
        int $taskId,
        ?int $occurrenceId,
        int $subtaskId,
        ?array $progress = null
    ): AdminNotification {
        $employee->loadMissing('user');
        $name = $employee->user->name ?? 'Employee';
        $completedAt = now()->toIso8601String();

        $data = [
            'employee_id' => (string) $employee->id,
            'employee_name' => $name,
            'task_id' => (string) $taskId,
            'task_title' => $taskTitle,
            'occurrence_id' => $occurrenceId !== null ? (string) $occurrenceId : '',
            'sub_task_id' => (string) $subtaskId,
            'sub_task_title' => $subtaskTitle,
            'completed_at' => $completedAt,
        ];

        if ($progress !== null) {
            $data['subtasks_done'] = (string) $progress['done'];
            $data['subtasks_total'] = (string) $progress['total'];
        }

        $bodyParams = [
            'employee' => $name,
            'subtask' => $subtaskTitle,
            'task' => $taskTitle,
        ];

        if ($progress !== null && $progress['total'] > 0) {
            $bodyParams['done'] = (string) $progress['done'];
            $bodyParams['total'] = (string) $progress['total'];
            $body = __('messages.admin_notify_subtask_completed_body_progress', $bodyParams);
        } else {
            $body = __('messages.admin_notify_subtask_completed_body', $bodyParams);
        }

        return $this->create(
            self::TYPE_EMPLOYEE_SUBTASK_COMPLETED,
            __('messages.admin_notify_subtask_completed_title'),
            $body,
            $data,
            $employee->id,
            $occurrenceId !== null ? 'employee_task_occurrence_subtask' : 'sub_employee_task',
            $subtaskId,
            true
        );
    }

    /**
     * @return array{done: int, total: int}|null
     */
    private function legacySubtaskProgress(?EmployeeTask $task): ?array
    {
        if (! $task) {
            return null;
        }

        $total = (int) $task->subTasks()->count();
        if ($total === 0) {
            return null;
        }

        return [
            'done' => (int) $task->subTasks()->where('status', 'completed')->count(),
            'total' => $total,
        ];
    }

    /**
     * @return array{done: int, total: int}|null
     */
    private function occurrenceSubtaskProgress(EmployeeTaskOccurrence $occurrence): ?array
    {
        $total = (int) $occurrence->subtasks()->count();
        if ($total === 0) {
            return null;
        }

        return [
            'done' => (int) $occurrence->subtasks()->where('status', 'completed')->count(),
            'total' => $total,
        ];
    }

    /**
     * @param  \Illuminate\Support\Collection<int, EmployeeTask>  $pendingTasks
     */
    public function notifyEmployeeLogoutWithPendingTasks(
        EmployeeDetail $employee,
        ?int $attendanceId,
        $pendingTasks,
        ?string $logoutTime = null
    ): ?AdminNotification {
        if ($pendingTasks->isEmpty()) {
            return null;
        }

        if ($this->hasLogoutPendingNotificationToday($employee->id)) {
            return null;
        }

        $employee->loadMissing('user');
        $name = $employee->user->name ?? __('messages.employee_default_name');
        $count = $pendingTasks->count();
        $time = $this->formatNotificationTime($logoutTime);

        $pendingList = $pendingTasks->map(fn (EmployeeTask $t) => [
            'id' => $t->id,
            'title' => $t->name,
            'status' => $t->status,
        ])->values()->all();

        $data = [
            'employee_id' => (string) $employee->id,
            'employee_name' => $name,
            'attendance_id' => $attendanceId !== null ? (string) $attendanceId : '',
            'pending_tasks_count' => (string) $count,
            'pending_tasks' => $pendingList,
            'logout_time' => $time,
        ];

        return $this->create(
            self::TYPE_EMPLOYEE_LOGOUT_PENDING_TASKS,
            __('messages.admin_notify_logout_pending_title'),
            __('messages.admin_notify_logout_pending_body', [
                'employee' => $name,
                'count' => (string) $count,
            ]),
            $data,
            $employee->id,
            $attendanceId !== null ? 'employee_attendance' : null,
            $attendanceId,
            true
        );
    }

    protected function formatNotificationTime(?string $isoOrDatetime = null): string
    {
        $tz = \App\Support\StoreTimezone::name(EmployeePendingTasksForToday::TIMEZONE);

        if ($isoOrDatetime !== null && trim($isoOrDatetime) !== '') {
            try {
                $at = Carbon::parse($isoOrDatetime)->timezone($tz);
            } catch (\Throwable) {
                $at = now($tz);
            }
        } else {
            $at = now($tz);
        }

        $date = $at->format('Y-m-d');
        $time = $at->locale('ar')->translatedFormat('g:i a');

        return "{$date} {$time}";
    }

    protected function attendanceSourceLabel(string $source): string
    {
        return match ($source) {
            'fingerprint' => __('messages.admin_notify_source_fingerprint'),
            'qr' => __('messages.admin_notify_source_qr'),
            'manual' => __('messages.admin_notify_source_manual'),
            'auto' => __('messages.admin_notify_source_auto'),
            default => '',
        };
    }

    private function humanFileSize(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $size = (float) $bytes;
        $unit = 0;

        while ($size >= 1024 && $unit < count($units) - 1) {
            $size /= 1024;
            $unit++;
        }

        return number_format($size, $unit === 0 ? 0 : 1).' '.$units[$unit];
    }

    public function hasAbsentReminderForDate(string $workDate): bool
    {
        return AdminNotification::query()
            ->where('type', self::TYPE_ATTENDANCE_ABSENT_REMINDER)
            ->where('data->work_date', $workDate)
            ->exists();
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    protected function withArabicLocale(callable $callback): mixed
    {
        $previous = App::getLocale();
        App::setLocale('ar');

        try {
            return $callback();
        } finally {
            App::setLocale($previous);
        }
    }

    public function notifyCheckDueSoon(IncomingCheck|OutgoingCheck $check, string $direction, string $reminderDate): ?AdminNotification
    {
        $relatedType = $check instanceof IncomingCheck ? 'incoming_check' : 'outgoing_check';
        $checkNumber = (string) ($check->check_id ?? $check->id);
        $dueDate = $check->due_date ? Carbon::parse($check->due_date)->toDateString() : '';
        $amount = (string) ($check->total ?? '');
        $bank = trim((string) ($check->bank_name ?? ''));
        $notes = trim((string) ($check->notes ?? ''));

        if ($this->checkDueReminderExists($relatedType, (int) $check->id, $reminderDate)) {
            return null;
        }

        $dirLabel = $direction === 'incoming' ? 'وارد' : 'صادر';

        $bodyParts = ["شيك {$dirLabel} رقم {$checkNumber}"];
        if ($bank !== '') {
            $bodyParts[] = "البنك: {$bank}";
        }
        $bodyParts[] = "تاريخ الاستحقاق: {$dueDate}";
        if ($notes !== '') {
            $bodyParts[] = "ملاحظة: {$notes}";
        }
        $body = implode(' - ', $bodyParts);

        $data = [
            'check_id' => (string) $check->id,
            'check_number' => $checkNumber,
            'check_type' => $direction,
            'amount' => $amount,
            'due_date' => $dueDate,
            'bank_name' => $bank,
            'notes' => $notes,
            'reminder_date' => $reminderDate,
        ];

        return $this->create(
            self::TYPE_CHECK_DUE_REMINDER,
            'تذكير باستحقاق شيك',
            $body,
            $data,
            null,
            $relatedType,
            (int) $check->id,
            true
        );
    }

    /**
     * @param  Collection<int, IncomingCheck>  $incoming
     * @param  Collection<int, OutgoingCheck>  $outgoing
     */
    public function notifyChecksDueSummary(
        Collection $incoming,
        Collection $outgoing,
        string $reminderDate,
        string $reminderSlot,
        string $dueOn
    ): ?AdminNotification {
        if ($incoming->isEmpty() && $outgoing->isEmpty()) {
            return null;
        }

        if (AdminNotification::query()
            ->where('type', self::TYPE_CHECK_DUE_REMINDER)
            ->where('related_type', 'checks_summary')
            ->where('data->reminder_date', $reminderDate)
            ->where('data->reminder_slot', $reminderSlot)
            ->exists()) {
            return null;
        }

        $checks = $incoming
            ->map(fn (IncomingCheck $check) => $this->checkSummaryItem($check, 'incoming'))
            ->concat($outgoing->map(fn (OutgoingCheck $check) => $this->checkSummaryItem($check, 'outgoing')))
            ->values();

        $totals = $checks
            ->groupBy('currency')
            ->map(fn (Collection $items, string $currency) => [
                'currency' => $currency,
                'amount' => round((float) $items->sum('amount'), 2),
            ])
            ->values();

        $count = $checks->count();
        $body = "لديك {$count} شيكات تستحق بتاريخ {$dueOn}: "
            .$incoming->count().' واردة و'.$outgoing->count().' صادرة';

        if ($totals->isNotEmpty()) {
            $body .= ' - '.$totals->map(
                fn (array $total) => number_format($total['amount'], 2).' '.$total['currency']
            )->implode('، ');
        }

        return $this->create(
            self::TYPE_CHECK_DUE_REMINDER,
            'تذكير باستحقاق الشيكات',
            $body,
            [
                'is_summary' => '1',
                'incoming_count' => (string) $incoming->count(),
                'outgoing_count' => (string) $outgoing->count(),
                'checks_count' => (string) $count,
                'due_date' => $dueOn,
                'reminder_date' => $reminderDate,
                'reminder_slot' => $reminderSlot,
                'totals' => $totals->all(),
                'checks' => $checks->all(),
            ],
            null,
            'checks_summary',
            null,
            true
        );
    }

    /** @return array<string, int|float|string> */
    protected function checkSummaryItem(IncomingCheck|OutgoingCheck $check, string $direction): array
    {
        $owner = $check instanceof IncomingCheck
            ? ($check->fromCustomer?->name ?? $check->fromSeller?->name ?? $check->toCustomer?->name ?? $check->toSeller?->name ?? '')
            : ($check->customer?->name ?? $check->seller?->name ?? '');

        return [
            'id' => (int) $check->id,
            'number' => (string) ($check->check_id ?? $check->id),
            'direction' => $direction,
            'owner' => (string) $owner,
            'bank' => trim((string) ($check->bank_name ?? '')),
            'amount' => round((float) ($check->total ?? 0), 2),
            'currency' => (string) ($check->currency ?: 'شيكل'),
            'due_date' => $check->due_date ? Carbon::parse($check->due_date)->toDateString() : '',
        ];
    }

    public function checkDueReminderExists(string $relatedType, int $checkId, string $reminderDate): bool
    {
        return AdminNotification::query()
            ->where('type', self::TYPE_CHECK_DUE_REMINDER)
            ->where('related_type', $relatedType)
            ->where('related_id', $checkId)
            ->where('data->reminder_date', $reminderDate)
            ->exists();
    }

    protected function hasLogoutPendingNotificationToday(int $employeeId): bool
    {
        return AdminNotification::query()
            ->where('type', self::TYPE_EMPLOYEE_LOGOUT_PENDING_TASKS)
            ->where('employee_id', $employeeId)
            ->whereDate('created_at', now()->toDateString())
            ->exists();
    }

    /**
     * @return array{sent: int, failed: int, token_count: int}
     */
    public function pushToAdminDevices(AdminNotification $notification): array
    {
        $tokensQuery = AdminDeviceToken::query();
        if ($notification->recipient_user_id !== null) {
            $tokensQuery->where('user_id', $notification->recipient_user_id);
        }

        $policy = $this->notificationControl->policyFor($notification->type);
        if ($notification->recipient_user_id === null && $policy?->audience === 'selected_users') {
            $tokensQuery->whereIn('user_id', $policy->recipient_user_ids ?: []);
        } elseif ($notification->recipient_user_id === null && $policy?->audience === 'roles') {
            $tokensQuery->whereHas('user', fn ($query) => $query
                ->whereIn('development_role', $policy->recipient_roles ?: []));
        }

        // Global admin notifications can contain data from any section.
        $devices = $tokensQuery->with('user')->get()
            ->filter(fn ($device) => $device->user?->isFullAdmin());
        $tokenCount = $devices->count();

        Log::info('Admin FCM broadcast start', [
            'notification_id' => $notification->id,
            'type' => $notification->type,
            'title' => $notification->title,
            'recipient_user_id' => $notification->recipient_user_id,
            'token_count' => $tokenCount,
            'channel_id' => FirebaseService::ADMIN_CHANNEL_ID,
        ]);

        if ($devices->isEmpty()) {
            Log::warning('Admin FCM broadcast skipped: no device tokens');

            return ['sent' => 0, 'failed' => 0, 'token_count' => 0];
        }

        $data = $this->buildFcmDataPayload($notification);
        $sent = 0;
        $failed = 0;

        foreach ($devices as $device) {
            $token = $device->fcm_token;
            $deliveryData = $this->notificationControl->deliveryData($notification->type, $device);
            $resolvedData = array_merge($data, $deliveryData);
            $attempt = null;
            if (\Illuminate\Support\Facades\Schema::hasTable('notification_delivery_attempts')) {
                $attempt = NotificationDeliveryAttempt::query()->create([
                    'admin_notification_id' => $notification->id,
                    'admin_device_token_id' => $device->id,
                    'requested_sound_id' => $policy?->sound_id,
                    'resolved_sound_id' => ($deliveryData['notification_sound_id'] ?? '') !== ''
                        ? (int) $deliveryData['notification_sound_id'] : null,
                    'status' => 'pending',
                    'channel_id' => $deliveryData['notification_channel_id'] ?? null,
                    'used_fallback' => ($deliveryData['notification_used_fallback'] ?? '0') === '1',
                ]);
            }
            try {
                $response = $this->firebaseService->sendToTokenQuietly(
                    $token,
                    $notification->title,
                    $notification->body,
                    $resolvedData
                );
                if ($response !== null) {
                    $sent++;
                    $attempt?->update(['status' => 'sent', 'sent_at' => now()]);
                } else {
                    $failed++;
                    $attempt?->update(['status' => 'failed', 'failure_reason' => 'FCM returned no response']);
                }
            } catch (\Throwable $e) {
                $failed++;
                $attempt?->update(['status' => 'failed', 'failure_reason' => mb_substr($e->getMessage(), 0, 2000)]);
                Log::error('Admin FCM broadcast token failure', [
                    'notification_id' => $notification->id,
                    'token_prefix' => substr($token, 0, 12).'…',
                    'error' => $e->getMessage(),
                ]);
            }
        }

        Log::info('Admin FCM broadcast finished', [
            'notification_id' => $notification->id,
            'sent' => $sent,
            'failed' => $failed,
            'token_count' => $tokenCount,
        ]);

        return [
            'sent' => $sent,
            'failed' => $failed,
            'token_count' => $tokenCount,
        ];
    }

    /**
     * Persist and deliver a Store-user notification through the existing
     * notification/template/FCM infrastructure. Store recipients continue
     * to use their existing users.fcm_token; no parallel token authority is
     * introduced.
     *
     * @param  array<string, scalar|null>  $data
     */
    public function createStoreRecipientNotification(
        User $recipient,
        string $type,
        string $title,
        string $body,
        array $data,
        ?string $relatedType = null,
        ?int $relatedId = null,
    ): ?AdminNotification {
        if ((method_exists($recipient, 'trashed') && $recipient->trashed())
            || $recipient->is_blocked
            || strcasecmp((string) $recipient->type, 'User') !== 0) {
            return null;
        }

        $this->assertSafeStoreNotificationData($data);
        $notification = $this->create(
            $type,
            $title,
            $body,
            $data,
            null,
            $relatedType,
            $relatedId,
            false,
            (int) $recipient->getKey(),
        );
        $policy = $this->notificationControl->policyFor($type);
        if (! $policy || $this->notificationControl->pushAllowedNow($policy)) {
            $this->pushToStoreUser($notification, $recipient);
        }

        return $notification;
    }

    public function pushToStoreUser(AdminNotification $notification, User $recipient): bool
    {
        if ((int) $notification->recipient_user_id !== (int) $recipient->getKey()
            || (method_exists($recipient, 'trashed') && $recipient->trashed())
            || $recipient->is_blocked
            || strcasecmp((string) $recipient->type, 'User') !== 0) {
            return false;
        }

        $token = trim((string) ($recipient->fcm_token ?? ''));
        if ($token === '') {
            return false;
        }

        return $this->firebaseService->sendToTokenQuietly(
            $token,
            $notification->title,
            $notification->body,
            $this->buildFcmDataPayload($notification),
        ) !== null;
    }

    /**
     * @return array<string, string>
     */
    public function buildFcmDataPayload(AdminNotification $notification): array
    {
        $row = $notification->fresh();
        $merged = array_merge($row->data ?? [], [
            'notification_id' => (string) $row->id,
            'type' => (string) $row->type,
            'related_type' => (string) ($row->related_type ?? ''),
            'related_id' => (string) ($row->related_id ?? ''),
            'employee_id' => (string) ($row->employee_id ?? ''),
            'recipient_user_id' => (string) ($row->recipient_user_id ?? ''),
            'task_id' => '',
            'check_id' => '',
        ]);

        if ($row->type === self::TYPE_EMPLOYEE_TASK_COMPLETED
            || $row->type === self::TYPE_EMPLOYEE_TASK_SUBMITTED
            || $row->type === self::TYPE_EMPLOYEE_SUBTASK_COMPLETED) {
            $merged['task_id'] = (string) (
                $merged['task_id']
                ?? $merged['occurrence_id']
                ?? $row->related_id
                ?? ''
            );
        }

        if ($row->type === self::TYPE_CHECK_DUE_REMINDER
            || $row->type === self::TYPE_CHECK_CASHED
            || $row->type === self::TYPE_CHECK_RETURNED) {
            $merged['check_id'] = (string) ($merged['check_id'] ?? $row->related_id ?? '');
        }

        return $this->stringifyData($merged);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    protected function stringifyData(array $data): array
    {
        $out = [];
        foreach ($data as $k => $v) {
            if (is_array($v) || is_object($v)) {
                $out[(string) $k] = json_encode($v, JSON_UNESCAPED_UNICODE);
            } elseif ($v === null) {
                $out[(string) $k] = '';
            } else {
                $out[(string) $k] = (string) $v;
            }
        }

        return $out;
    }

    /** @param array<string, scalar|null> $data */
    private function assertSafeStoreNotificationData(array $data): void
    {
        $forbidden = ['debt', 'credit_limit', 'phone', 'address', 'token', 'otp', 'password', 'payment', 'credential'];
        foreach (array_keys($data) as $key) {
            $normalized = mb_strtolower((string) $key);
            if (collect($forbidden)->contains(fn (string $value) => str_contains($normalized, $value))) {
                throw new \InvalidArgumentException('Sensitive data is not allowed in Store notification payloads.');
            }
        }

        $destination = (string) ($data['destination_type'] ?? 'none');
        if (! in_array($destination, ['none', 'order', 'product', 'listing', 'category', 'promotion', 'support_conversation', 'home', 'url'], true)) {
            throw new \InvalidArgumentException('Unsupported Store notification destination.');
        }
        $destinationId = $data['destination_id'] ?? null;
        $withoutId = in_array($destination, ['none', 'home', 'url'], true);
        if (($withoutId && $destinationId !== null && $destinationId !== '')
            || (! $withoutId && (! is_numeric($destinationId) || (int) $destinationId < 1))) {
            throw new \InvalidArgumentException('Store notification destination metadata is invalid.');
        }
        if ($destination === 'url') {
            $url = (string) ($data['destination_url'] ?? '');
            $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
            if (! filter_var($url, FILTER_VALIDATE_URL) || ! in_array($scheme, ['http', 'https'], true)) {
                throw new \InvalidArgumentException('Store notification URL is invalid.');
            }
        }
    }
}
