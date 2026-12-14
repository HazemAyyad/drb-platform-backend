<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\API\FingerprintPushController;
use App\Models\Platform\Store;
use App\Tenancy\Operations\StoreOperationLock;
use App\Tenancy\Operations\TenantExecution;
use App\Tenancy\Runtime\IntegrationConnections;
use App\Tenancy\StoreResolver;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Http\Request;

/** Authenticate the configured clock centrally before selecting a tenant DB. */
final class FingerprintIngressController
{
    public function handle(Request $request, string $store, string $action)
    {
        return $this->receive($request, $store, $action, false);
    }

    public function receive(Request $request, string $store, string $action, bool $processPending)
    {
        abort_unless(config('platform.mode') === 'platform' && config('platform_runtime.enabled'), 404);
        abort_if($request->bearerToken() || $request->allFiles() !== [] || strlen($request->getContent()) > 262144, 422);
        $sn = trim((string) ($request->query('SN') ?? $request->query('sn') ?? ''));
        $token = trim((string) ($request->header('X-ADMS-Token') ?? $request->header('X-ZKTeco-Token') ?? $request->query('token') ?? ''));
        try {
            $connection = app(IntegrationConnections::class)->require($store, 'fingerprint');
        } catch (\Throwable) {
            throw new TenantAccessDenied('fingerprint_authentication_required', 401);
        }
        if ($sn === '' || ! hash_equals($connection['device_serial'], $sn) || strlen($connection['webhook_secret']) < 32 || ! hash_equals($connection['webhook_secret'], $token)) {
            throw new TenantAccessDenied('fingerprint_authentication_required', 401);
        }
        abort_if($request->hasHeader('X-Store-ID') && $request->header('X-Store-ID') !== $store, 403);
        $tenant = Store::findOrFail($store);
        app(StoreResolver::class)->requireStore($tenant);

        return app(StoreOperationLock::class)->run($store, fn () => app(TenantExecution::class)->runStorefront($tenant, function ($db) use ($request, $action, $store, $sn, $processPending) {
            $response = $db->transaction(function () use ($request, $action, $store, $sn, $db) {
                $fingerprint = hash('sha256', json_encode([$action, $sn, $request->query('table'), $request->getContent()], JSON_THROW_ON_ERROR));
                $key = 'platform_fingerprint_receipt_'.$fingerprint;
                if ($request->isMethod('POST') && $db->table('app_settings')->where('key', $key)->exists()) {
                    return response('OK', 200)->header('Content-Type', 'text/plain');
                }
                $controller = app(FingerprintPushController::class);
                $result = match ($action) {
                    'cdata' => $controller->iclockCdata($request), 'getrequest' => $controller->iclockGetRequest($request), 'devicecmd' => $controller->iclockDevicecmd($request), default => abort(404)
                };
                if ($request->isMethod('POST') && $result->getContent() === 'ERROR') {
                    throw new TenantAccessDenied('fingerprint_ingest_failed', 503);
                }
                if ($request->isMethod('POST') && $result->getContent() === 'OK') {
                    $db->table('app_settings')->insert(['key' => $key, 'value' => '1', 'created_at' => now(), 'updated_at' => now()]);
                }
                $result->headers->set('X-Store-ID', $store);
                $result->headers->set('Cache-Control','no-store');

                return $result;
            });
            // Receipt must stay committed if processing fails. A later heartbeat
            // drains pending records, including after a duplicate upload.
            if ($processPending && $response->isSuccessful()) {
                $db->transaction(function () use ($store) {
                    $pending = \App\Models\FingerprintRawLog::where('processing_status', 'pending')
                        ->where('raw_payload->platform_store_id', $store)->orderBy('scan_time')
                        ->limit(200)->lockForUpdate()->get();
                    foreach ($pending as $row) {
                        app(\App\Services\FingerprintAttendanceProcessor::class)->processRawLog($row);
                    }
                });
            }

            return $response;
        }, false));
    }
}
