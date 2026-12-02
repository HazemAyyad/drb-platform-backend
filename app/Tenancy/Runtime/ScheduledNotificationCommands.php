<?php

namespace App\Tenancy\Runtime;

use App\Models\Platform\Store;
use App\Tenancy\Operations\OperationFailed;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;

/** Audited notification-only commands; no mail, SMS, provider polling or files. */
final class ScheduledNotificationCommands
{
    public const TASKS = ['checks:send-due-reminders', 'notes:send-due-reminders',
        'employees:send-daily-task-reminders', 'employees:send-hourly-reminders',
        'goals:send-daily-summary', 'goals:send-no-progress-reminders',
        'sales-daily:notify-previous-day-open', 'maintenance-daily:notify-previous-day-open',
        'attendance:notify-absent-employees', 'online-store:notify-low-stock', 'employees:dispatch-task-reminders'];

    public static function handles(string $task): bool
    {
        return in_array($task, self::TASKS, true);
    }

    public function execute(Store $store, string $task): void
    {
        if (! self::handles($task)) {
            throw new OperationFailed('runtime_command_adapter_required');
        }
        app(RuntimeScope::class)->run($store, function ($connection) use ($store, $task) {
            if (! $connection->getSchemaBuilder()->hasTable('cron_job_logs')) {
                throw new OperationFailed('notification_receipt_journal_required');
            }
            $previous = Cache::getFacadeRoot();
            $guard = app(NotificationRunGuard::class);
            $guard->begin();
            try {
                Cache::swap(new Repository(new ScheduledReminderReceipts($connection, $store->id, config('platform_runtime.environment'))));
                $connection->transaction(function () use ($guard, $task) {
                    if (Artisan::call($task) !== 0) {
                        throw new OperationFailed('runtime_command_failed');
                    }
                    $guard->assertHealthy();
                });
            } finally {
                Cache::swap($previous);
                $guard->end();
            }
        });
    }
}
