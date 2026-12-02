<?php

namespace App\Tenancy\Runtime;

use App\Tenancy\Operations\OperationFailed;
use Carbon\CarbonImmutable;
use Cron\CronExpression;

final class TaskCatalog
{
    /** The 24 original schedule entries, without resolving any tenant settings centrally. */
    public function all(): array
    {
        return [
            'assets:run-monthly-depreciation' => ['cron' => '5 0 1 * *'],
            'checks:send-due-reminders' => ['cron' => '0 0,1 * * *', 'requires' => ['fcm']],
            'checks:dispatch-sms-notifications' => ['cron' => '*/5 * * * *', 'requires' => ['sms', 'fcm']],
            'whatsapp:send-no-reply-reminders' => ['cron' => '*/5 * * * *', 'requires' => ['whatsapp']],
            'notes:send-due-reminders' => ['cron' => '* * * * *', 'requires' => ['fcm']],
            'employees:send-daily-task-reminders' => ['cron' => '0 10 * * *', 'requires' => ['fcm']],
            'goals:send-daily-summary' => ['cron' => '0 0,12 * * *', 'requires' => ['fcm']],
            'goals:send-no-progress-reminders' => ['cron' => '0 23 * * *', 'requires' => ['fcm']],
            'sales-daily:notify-previous-day-open' => ['cron' => '*/30 10-23 * * *', 'requires' => ['fcm']],
            'maintenance-daily:notify-previous-day-open' => ['cron' => '*/30 10-23 * * *', 'requires' => ['fcm']],
            'employees:send-hourly-reminders' => ['cron' => '0 7-21 * * *', 'requires' => ['fcm']],
            'employees:dispatch-task-reminders' => ['cron' => '*/5 * * * *', 'requires' => ['fcm']],
            'employees:dispatch-operational-reminders' => ['cron' => '*/5 * * * *', 'requires' => ['fcm']],
            'employees:mark-overdue-tasks' => ['cron' => '0 * * * *', 'requires' => ['fcm']],
            'fingerprint:process-pending' => ['cron' => '* * * * *', 'requires' => ['fingerprint']],
            'attendance:notify-absent-employees' => ['cron' => '0 15 * * *', 'requires' => ['fcm']],
            'shiply:sync-addresses' => ['cron' => '0 3 * * *', 'requires' => ['shiply']],
            'employee-tasks:ensure-occurrences' => ['cron' => '10 0 * * *'],
            'employee-points:run-rules' => ['cron' => '10 2 * * *'],
            'special-tasks:rollover-weekly' => ['cron' => '0 0 * * 6'],
            'database:backup' => ['cron' => '0 * * * *', 'handler' => 'backup'],
            'online-store:purge-checkout-attempts' => ['cron' => '0 * * * *'],
            'online-store:notify-low-stock' => ['cron' => '0 * * * *', 'requires' => ['fcm']],
            // A central worker must never start another tenant-unaware worker.
            'stock-images:queue-work' => ['cron' => '* * * * *', 'handler' => 'export-queue'],
        ];
    }

    public function get(string $task): array
    {
        return $this->all()[$task] ?? throw new OperationFailed('unknown_runtime_task');
    }

    public function due(string $task, CarbonImmutable $at, string $timezone): bool
    {
        $spec = $this->get($task);

        return (new CronExpression($spec['cron']))->isDue($at, $timezone);
    }
}
