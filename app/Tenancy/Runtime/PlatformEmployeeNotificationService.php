<?php

namespace App\Tenancy\Runtime;

use App\Models\EmployeeDetail;
use App\Models\EmployeeNotification;
use App\Services\EmployeeNotificationService;

class PlatformEmployeeNotificationService extends EmployeeNotificationService
{
    public function pushToEmployee(EmployeeDetail $employee, EmployeeNotification $notification): bool
    {
        $employee->loadMissing('user');
        if ($employee->is_suspended || ! $employee->user || $employee->user->is_blocked) {
            return false;
        }

        return app(BusinessPushOutbox::class)->users('admin', [(int) $employee->user_id], $notification->title, $notification->body, ['type' => $notification->type]) > 0;
    }
}
