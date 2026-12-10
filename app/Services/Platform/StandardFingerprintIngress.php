<?php

namespace App\Services\Platform;

use App\Http\Controllers\Platform\FingerprintIngressController;
use App\Models\Platform\Store;
use App\Tenancy\Operations\StoreOperationLock;
use App\Tenancy\PlatformConnectionWarmup;
use App\Tenancy\Runtime\IntegrationConnections;
use App\Tenancy\Operations\TenantExecution;
use App\Models\FingerprintRawLog;
use App\Services\FingerprintAttendanceProcessor;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** Opt-in bridge for clocks that can change their hostname, but not their URL or headers. */
final class StandardFingerprintIngress
{
    public function handle(Request $request, string $action): Response
    {
        try {
            $observedSerial = $request->query('SN') ?? $request->query('sn');
            if (Cache::store('file')->add('adms-connection-observation:'.hash('sha256', (string) $request->ip()), true, 60)) {
                Log::warning('fingerprint.standard_connection', [
                    'source_ip' => $request->ip(), 'action' => $action, 'method' => $request->method(),
                    'body_bytes' => strlen($request->getContent()),
                    'serial_sha256' => is_string($observedSerial) ? hash('sha256', $observedSerial) : null,
                ]);
            }
            abort_unless(config('platform.mode') === 'platform' && config('platform_runtime.enabled'), 404);
            abort_unless(in_array($request->method(), ['GET', 'POST'], true), 405);
            abort_if($request->bearerToken() || $request->allFiles() !== [] || strlen($request->getContent()) > 262144, 422);
            $sn = $request->query('SN') ?? $request->query('sn');
            abort_unless(is_string($sn) && preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $sn), 401);

            $limiter = new RateLimiter(Cache::store('file'));
            $key = 'standard-adms:'.hash('sha256', (string) $request->ip());
            abort_if($limiter->tooManyAttempts($key, 120), 429);
            $limiter->hit($key, 60);
            app(PlatformConnectionWarmup::class)->connect();
            $bindings = DB::connection('platform')->table('platform_integration_connections')
                ->where('provider', 'fingerprint')->where('environment', config('platform_runtime.environment'))
                ->where('enabled', true)->get();
            $matches = [];
            foreach ($bindings as $binding) {
                $settings = json_decode(Crypt::decryptString($binding->encrypted_settings), true, flags: JSON_THROW_ON_ERROR);
                if (($settings['device_serial'] ?? null) === $sn) {
                    $matches[] = [$binding, $settings];
                }
            }
            // Never select a tenant from a caller-supplied store ID, or an ambiguous serial.
            abort_unless(count($matches) === 1, 401);
            [$binding, $settings] = $matches[0];
            $sourceAllowed = isset($settings['adms_source_ip']) && hash_equals($settings['adms_source_ip'], (string) $request->ip());
            if (! $sourceAllowed && Cache::store('file')->add($key.':source-rejected:'.$binding->store_id, true, 300)) {
                // Connection diagnostics only: never log attendance bodies or tokens.
                Log::warning('fingerprint.standard_source_rejected', ['store_id' => $binding->store_id, 'source_ip' => $request->ip()]);
            }
            abort_unless($sourceAllowed, 401);
            $settings = app(IntegrationConnections::class)->require($binding->store_id, 'fingerprint');

            // The original clock has no token support. Its explicit serial/IP binding is
            // checked centrally; only this private clone receives the internal token.
            $forwarded = clone $request;
            $forwarded->headers->set('X-ADMS-Token', $settings['webhook_secret']);
            $response = app(FingerprintIngressController::class)->handle($forwarded, $binding->store_id, $action);
            if ($response->isSuccessful()) {
                // Drain at most 200 newly tagged logs on uploads and heartbeats. This
                // also retries processing after a committed receipt; imported logs
                // remain untouched, and no unrelated scheduled tasks are enabled.
                app(StoreOperationLock::class)->run($binding->store_id, fn () =>
                    app(TenantExecution::class)->runStorefront(Store::findOrFail($binding->store_id), fn ($db) => $db->transaction(function () use ($binding) {
                        foreach (FingerprintRawLog::where('processing_status', 'pending')->where('raw_payload->platform_store_id', $binding->store_id)->orderBy('scan_time')->limit(200)->lockForUpdate()->get() as $row) {
                            app(FingerprintAttendanceProcessor::class)->processRawLog($row);
                        }
                    }), false));
            }
            return $response;
        } catch (HttpExceptionInterface $error) {
            Log::warning('fingerprint.standard_rejected', ['status' => $error->getStatusCode(), 'body_bytes' => strlen($request->getContent())]);
            return response('ERROR', $error->getStatusCode())->header('Content-Type', 'text/plain')->header('Cache-Control', 'no-store');
        } catch (\Throwable $error) {
            Log::warning('fingerprint.standard_failed', ['exception_type' => get_class($error)]);
            return response('ERROR', 503)->header('Content-Type', 'text/plain')->header('Cache-Control', 'no-store');
        }
    }
}
