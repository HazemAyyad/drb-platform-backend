<?php

namespace App\Tenancy\Runtime;

use App\Models\EmployeeDetail;
use App\Models\EmployeeNotification;
use App\Services\EmployeeNotificationService;

class PlatformEmployeeNotificationService extends EmployeeNotificationService
{
    public function create(EmployeeDetail $employee, string $type, string $title, string $body, array $data = [],
        ?string $relatedType = null, ?int $relatedId = null, bool $sendPush = true): ?EmployeeNotification
    {
        try {
            return parent::create($employee, $type, $title, $body, $data, $relatedType, $relatedId, $sendPush);
        } catch (\Throwable $error) {
            app(NotificationRunGuard::class)->failed();
            throw $error;
        }
    }

    public function sendDailyTaskReminders(bool $force = false): array
    {
        $stats = parent::sendDailyTaskReminders($force);
        if (($stats['failed'] ?? 0) > 0) {
            app(NotificationRunGuard::class)->failed();
        }

        return $stats;
    }

    public function sendHourlyReminders(bool $force = false): array
    {
        $stats = parent::sendHourlyReminders($force);
        if (($stats['failed'] ?? 0) > 0) {
            app(NotificationRunGuard::class)->failed();
        }

        return $stats;
    }

    public function pushToEmployee(EmployeeDetail $employee, EmployeeNotification $notification): bool
    {
        $employee->loadMissing('user');
        if ($employee->is_suspended || ! $employee->user || $employee->user->is_blocked) {
            return false;
        }

        return app(BusinessPushOutbox::class)->users('admin', [(int) $employee->user_id], $notification->title, $notification->body,
            (array) $notification->data + ['type' => $notification->type]) > 0;
    }
}
