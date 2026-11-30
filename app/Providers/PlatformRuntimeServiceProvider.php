<?php

namespace App\Providers;

use App\Jobs\RunTenantOperation;
use App\Jobs\RunTenantTask;
use App\Services\AdminNotificationService;
use App\Services\EmployeeNotificationService;
use App\Services\FirebaseService;
use App\Services\Platform\EmployeePrivateMedia;
use App\Tenancy\Operations\OperationFailed;
use App\Tenancy\Runtime\NotificationRunGuard;
use App\Tenancy\Runtime\PlatformAdminNotificationService;
use App\Tenancy\Runtime\PlatformEmployeeNotificationService;
use App\Tenancy\Runtime\PlatformFirebaseService;
use App\Tenancy\TenantContext;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Queue;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class PlatformRuntimeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (config('platform.mode') === 'platform') {
            $this->app->singleton(NotificationRunGuard::class);
            $this->app->singleton(EmployeePrivateMedia::class);
            $this->app->bind(FirebaseService::class, PlatformFirebaseService::class);
            $this->app->bind(AdminNotificationService::class, PlatformAdminNotificationService::class);
            $this->app->bind(EmployeeNotificationService::class, PlatformEmployeeNotificationService::class);
        }
    }

    public function boot(): void
    {
        Queue::createPayloadUsing(function ($connection, $queue, $payload) {
            if (config('platform.mode') !== 'platform') {
                return [];
            }
            $command = $payload['data']['commandName'] ?? null;
            $valid = ($command instanceof RunTenantTask && $queue === 'tenant-runtime')
                || ($command instanceof RunTenantOperation && $queue === 'tenant-operations');
            if ($connection !== 'platform' || ! $valid) {
                throw new OperationFailed('unscoped_queue_job_forbidden');
            }

            return [];
        });
        Event::listen(JobProcessing::class, function (JobProcessing $event) {
            if (config('platform.mode') !== 'platform') {
                return;
            }
            $name = $event->job->payload()['data']['commandName'] ?? null;
            $valid = ($name === RunTenantTask::class && $event->job->getQueue() === 'tenant-runtime')
                || ($name === RunTenantOperation::class && $event->job->getQueue() === 'tenant-operations');
            if ($event->connectionName !== 'platform' || ! $valid || app(TenantContext::class)->active()) {
                throw new OperationFailed('unscoped_queue_job_forbidden');
            }
        });
    }
}
