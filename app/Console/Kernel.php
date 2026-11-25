<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;
use App\Support\ShiplySettings;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        if (config('platform.mode') === 'platform') {
            if (config('platform_runtime.enabled')) {
                $schedule->command('platform:runtime dispatch')->everyMinute()->withoutOverlapping()->onOneServer();
            }
            return;
        }
        if (config('platform.mode') !== 'legacy') {
            // Legacy schedulers have no store UUID; never run them centrally.
            return;
        }
        $schedule->command('assets:run-monthly-depreciation')
            ->monthlyOn(1, '00:05')
            ->timezone('Asia/Hebron')
            ->withoutOverlapping()
            ->onOneServer();

        $schedule->command('checks:send-due-reminders')
            ->twiceDaily(0, 1)
            ->timezone('Asia/Hebron')
            ->withoutOverlapping();

        $schedule->command('checks:dispatch-sms-notifications')
            ->everyFiveMinutes()
            ->timezone('Asia/Hebron');

        $schedule->command('whatsapp:send-no-reply-reminders')
            ->everyFiveMinutes()
            ->timezone('Asia/Hebron')
            ->withoutOverlapping()
            ->onOneServer();

        $schedule->command('notes:send-due-reminders')
            ->everyMinute()
            ->timezone('Asia/Hebron')
            ->withoutOverlapping();

        $schedule->command('employees:send-daily-task-reminders')
            ->dailyAt('10:00')
            ->timezone('Asia/Hebron');

        $schedule->command('goals:send-daily-summary')
            ->twiceDaily(0, 12)
            ->timezone('Asia/Hebron')
            ->withoutOverlapping();

        $schedule->command('goals:send-no-progress-reminders')
            ->dailyAt('23:00')
            ->timezone('Asia/Hebron')
            ->withoutOverlapping();

        $schedule->command('sales-daily:notify-previous-day-open')
            ->everyThirtyMinutes()
            ->timezone('Asia/Hebron')
            ->between('10:00', '23:59');

        $schedule->command('maintenance-daily:notify-previous-day-open')
            ->everyThirtyMinutes()
            ->timezone('Asia/Hebron')
            ->between('10:00', '23:59');

        $schedule->command('employees:send-hourly-reminders')
            ->hourly()
            ->timezone('Asia/Hebron')
            ->between('7:00', '21:00');

        $schedule->command('employees:dispatch-task-reminders')
            ->everyFiveMinutes()
            ->timezone('Asia/Hebron');

        $schedule->command('employees:dispatch-operational-reminders')
            ->everyFiveMinutes()
            ->timezone('Asia/Hebron');

        $schedule->command('employees:mark-overdue-tasks')
            ->hourly()
            ->timezone('Asia/Hebron');

        $schedule->command('fingerprint:process-pending')
            ->everyMinute()
            ->timezone('Asia/Hebron');

        $schedule->command('attendance:notify-absent-employees')
            ->dailyAt('15:00')
            ->timezone('Asia/Hebron');

        $schedule->command('shiply:sync-addresses', [
            '--mode' => ShiplySettings::mode(),
        ])
            ->dailyAt('03:00')
            ->timezone('Asia/Hebron');

        $schedule->command('employee-tasks:ensure-occurrences')
            ->dailyAt('00:10')
            ->timezone('Asia/Hebron');

        $schedule->command('employee-points:run-rules')
            ->dailyAt('02:10')
            ->timezone('Asia/Hebron')
            ->withoutOverlapping();

        $schedule->command('special-tasks:rollover-weekly')
            ->weeklyOn(6, '00:00')
            ->timezone('Asia/Hebron')
            ->withoutOverlapping();

        $schedule->command('database:backup')
            ->hourly()
            ->timezone('Asia/Hebron')
            ->withoutOverlapping()
            ->runInBackground();

        $schedule->command('online-store:purge-checkout-attempts')
            ->hourly()
            ->timezone('Asia/Hebron')
            ->withoutOverlapping();

        $schedule->command('online-store:notify-low-stock')
            ->hourly()
            ->timezone('Asia/Hebron')
            ->withoutOverlapping()
            ->onOneServer();

        $schedule->command('stock-images:queue-work')
            ->everyMinute()
            ->timezone('Asia/Hebron')
            ->withoutOverlapping(720)
            ->runInBackground();
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
