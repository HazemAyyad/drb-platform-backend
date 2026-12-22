<?php

namespace App\Tenancy\Runtime;

use App\Models\FingerprintRawLog;
use App\Models\Platform\Store;
use App\Services\EmployeeReminderService;
use App\Services\FingerprintAttendanceProcessor;
use App\Services\Platform\StockExportFiles;
use App\Services\ShiplyService;
use App\Services\WhatsApp\WhatsAppCloudApiService;
use App\Services\WhatsApp\WhatsAppNoReplyReminderService;
use App\Tenancy\Operations\OperationFailed;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

class TaskHandlers
{
    public function assertKnown(string $task): void
    {
        if (! in_array($task, ['runtime.health', 'runtime.recovery-mail', 'runtime.notification-mail', 'runtime.shiply-status', 'runtime.meta-poll', 'runtime.push', 'runtime.webhook'], true)) {
            app(TaskCatalog::class)->get($task);
        }
    }

    public function execute(Store $store, object $run, array $payload): void
    {
        if ($run->task === 'runtime.health') {
            app(RuntimeScope::class)->run($store, fn ($db) => $db->select('select 1'));

            return;
        }
        if ($run->task === 'runtime.recovery-mail') {
            app(RecoveryDelivery::class)->deliver($store, $run, $payload);

            return;
        }
        if ($run->task === 'runtime.notification-mail') {
            app(NotificationMailOutbox::class)->deliver($store, $payload);

            return;
        }
        if($run->task === 'runtime.shiply-status') { app(ShiplyStatusPoll::class)->execute($store); return; }
        if ($run->task === 'runtime.meta-poll') { app(MetaConversationPoll::class)->execute($store); return; }
        if ($run->task === 'runtime.push') {
            app(PushRegistry::class)->deliver($store, $run, $payload);

            return;
        }
        if ($run->task === 'runtime.webhook') {
            // Inbound provider processing is enabled alongside that provider's audited adapter.
            throw new OperationFailed('webhook_adapter_not_enabled');
        }
        $spec = app(TaskCatalog::class)->get($run->task);
        foreach ($spec['requires'] ?? [] as $provider) {
            app(IntegrationConnections::class)->require($store->id, $provider);
        }
        if (ScheduledNotificationCommands::handles($run->task)) {
            app(ScheduledNotificationCommands::class)->execute($store, $run->task);

            return;
        }
        if ($run->task === 'employees:dispatch-operational-reminders') {
            app(RuntimeScope::class)->run($store, fn ($db) => $db->transaction(function () {
                $stats = app(EmployeeReminderService::class)->sendDueNotifications();
                if ($stats['failed'] > 0) {
                    // The platform sender writes only to the tenant outbox. Keep
                    // occurrence/history/inbox/push committed together on retry.
                    throw new OperationFailed('runtime_command_failed');
                }
            }));

            return;
        }
        if ($run->task === 'fingerprint:process-pending') {
            app(RuntimeScope::class)->run($store, fn ($db) => $db->transaction(function () use ($store) {
                $rows = FingerprintRawLog::where('processing_status', 'pending')->where('raw_payload->platform_store_id', $store->id)->orderBy('scan_time')->limit(200)->lockForUpdate()->get();
                foreach ($rows as $row) {
                    app(FingerprintAttendanceProcessor::class)->processRawLog($row);
                }
            }));

            return;
        }
        if ($run->task === 'shiply:sync-addresses') {
            app(RuntimeScope::class)->run($store, fn () => app(ShiplyService::class)->syncAddresses());

            return;
        }
        if ($run->task === 'checks:dispatch-sms-notifications') {
            $providers = DB::connection('platform')->table('platform_integration_connections')->where([
                'store_id' => $store->id, 'environment' => config('platform_runtime.environment'), 'enabled' => true,
            ])->whereIn('provider', ['sms', 'fcm'])->pluck('provider')->all();
            if ($providers === []) throw new OperationFailed('integration_not_configured');
            $channels = [];
            foreach ($providers as $provider) {
                app(IntegrationConnections::class)->require($store->id, $provider);
                $channels[] = $provider === 'fcm' ? 'push' : 'sms';
            }
            $previous = config('platform_runtime.external_delivery_enabled');
            try {
                config()->set('platform_runtime.external_delivery_enabled', in_array('sms', $channels, true));
                app(RuntimeScope::class)->run($store, function () use ($run, $channels) {
                    if (Artisan::call($run->task, ['--channel' => $channels]) !== 0) throw new OperationFailed('runtime_command_failed');
                });
            } finally {
                config()->set('platform_runtime.external_delivery_enabled', $previous);
            }
            return;
        }
        if ($run->task === 'whatsapp:send-no-reply-reminders') {
            $binding = app(IntegrationConnections::class)->require($store->id, 'whatsapp');
            app(RuntimeScope::class)->run($store, function () use ($binding) {
                $stats = app(WhatsAppNoReplyReminderService::class)->sendDue(
                    new WhatsAppCloudApiService(platformBinding: $binding), $binding['phone_number_id']);
                if ($stats['failed'] > 0) throw new OperationFailed('runtime_command_failed');
            });
            return;
        }
        if (($spec['handler'] ?? null) === 'backup') {
            app(RuntimeScope::class)->run($store, fn () => app(ScheduledDatabaseBackup::class)->create($store, $run->id));

            return;
        }
        if (($spec['handler'] ?? null) === 'export-queue') {
            app(RuntimeScope::class)->run($store, fn () => app(StockExportFiles::class)->processPending());

            return;
        }
        // These tasks have no external transport or filesystem subprocess. Further
        // command families are admitted only with their provider and side-effect audit.
        if (! in_array($run->task, [
            'assets:run-monthly-depreciation', 'employees:mark-overdue-tasks',
            'employee-tasks:ensure-occurrences', 'employee-points:run-rules',
            'special-tasks:rollover-weekly', 'online-store:purge-checkout-attempts',
        ], true)) {
            throw new OperationFailed('runtime_command_adapter_required');
        }
        app(RuntimeScope::class)->run($store, function () use ($run) {
            // Artisan output is deliberately not stored; it can include customer data.
            if (Artisan::call($run->task) !== 0) {
                throw new OperationFailed('runtime_command_failed');
            }
        });
    }
}
