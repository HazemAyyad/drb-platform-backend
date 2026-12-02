<?php

namespace App\Tenancy\Runtime;

use App\Tenancy\Operations\OperationFailed;
use App\Tenancy\TenantAccessDenied;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Durable receipts survive tenant rollback; only newly claimed parcels may mutate. */
final class OwnedShiplyGateway
{
    private function connection(?string $mode): object
    {
        if (! app(TenantContext::class)->active()) {
            throw new TenantAccessDenied('shiply_store_context_required', 503);
        }
        $store = app(TenantContext::class)->store();
        $settings = app(IntegrationConnections::class)->require($store->id, 'shiply');
        if ($mode !== null && $settings['mode'] !== $mode) {
            throw new TenantAccessDenied('shiply_mode_mismatch');
        }
        $row = DB::connection('platform')->table('platform_integration_connections')->where('store_id', $store->id)->where('environment', config('platform_runtime.environment'))->where('provider', 'shiply')->where('enabled', true)->first();
        if (! $row) {
            throw new OperationFailed('integration_not_configured');
        }
        $row->settings = $settings;

        return $row;
    }

    private function resourceHash(object $connection, string $code): string
    {
        return hash('sha256', $connection->settings['mode'].'|'.hash('sha256', $connection->settings['api_key']).'|'.$code);
    }

    public function owned(string $code, ?string $mode = null, bool $readOnly = false): void
    {
        $connection = $this->connection($mode);
        if (! preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $code)) {
            throw new TenantAccessDenied('shiply_parcel_not_owned', 404);
        }
        $own = DB::connection('platform')->table('platform_integration_routes')->where('environment', config('platform_runtime.environment'))
            ->where('provider', 'shiply-parcel')->where('identifier_hash', $this->resourceHash($connection, $code))->where('connection_id', $connection->id)->where('enabled', true)->exists();
        if ($own) {
            return;
        }
        // History may be read through this shop's imported delivery record; it cannot
        // authorize cancellation, reassignment or uploading to the original parcel.
        if ($readOnly && DB::table('sales_order_deliveries')->where('shiply_parcel_code', $code)->exists()) {
            return;
        }
        throw new TenantAccessDenied('shiply_parcel_not_owned', 404);
    }

    public function claim(string $code, ?string $mode = null): void
    {
        $connection = $this->connection($mode);
        if (! preg_match('/^[A-Za-z0-9_.-]{1,128}$/D', $code)) {
            throw new OperationFailed('shiply_invalid_parcel_receipt');
        }
        $key = ['environment' => config('platform_runtime.environment'), 'provider' => 'shiply-parcel', 'identifier_hash' => $this->resourceHash($connection, $code)];
        $db = DB::connection('platform');
        if (DB::table('sales_order_deliveries')->where('shiply_parcel_code', $code)->exists() && ! $db->table('platform_integration_routes')->where($key)->where('connection_id', $connection->id)->where('enabled', true)->exists()) {
            throw new OperationFailed('shiply_existing_parcel_cannot_be_claimed');
        }
        $db->transaction(function () use ($db, $key, $connection) {
            $db->table('platform_integration_routes')->insertOrIgnore($key + ['id' => (string) Str::uuid(), 'connection_id' => $connection->id, 'enabled' => true, 'created_at' => now(), 'updated_at' => now()]);
            $row = $db->table('platform_integration_routes')->where($key)->first();
            if (! $row || $row->connection_id !== $connection->id || ! $row->enabled) {
                throw new OperationFailed('shiply_parcel_claim_conflict');
            }
        });
    }

    public function call(string $method, string $path, array $payload, ?string $mode, Closure $send, array $files = []): array
    {
        $method = strtoupper($method);
        $connection = $this->connection($mode);
        if ($method === 'GET' && preg_match('~^/parcels/([A-Za-z0-9_.-]{1,128})$~D', $path, $read)) {
            $this->owned($read[1], $mode, true);

            return $send();
        }
        $create = $method === 'POST' && $path === '/parcels/create';
        $content = $method === 'POST' && $path === '/parcel-content/create';
        $mutation = $method === 'GET' && preg_match('~^/parcels/(?:cancel|assignQRCode)/([A-Za-z0-9_.-]{1,128})$~D', $path, $parcel);
        if (! $create && ! $content && ! $mutation) {
            throw new TenantAccessDenied('shiply_endpoint_not_reviewed', 503);
        }
        if (! config('platform_runtime.shiply_writes_enabled')) {
            throw new TenantAccessDenied('shiply_writes_not_activated', 503);
        }
        if (! $create) {
            $this->owned($content ? (string) ($payload['parcel_code'] ?? '') : $parcel[1], $mode);
        }
        $operation = strtolower((string) request()->header('X-Operation-ID'));
        if (! Str::isUuid($operation)) {
            throw new TenantAccessDenied('shiply_operation_identity_required', 422);
        }
        $central = DB::connection('platform');
        if (! $central->getSchemaBuilder()->hasTable('platform_provider_calls')) {
            throw new OperationFailed('provider_receipt_schema_required');
        }
        $sequence = request()->attributes->get('platform_shiply_steps', []);
        $base = $method.' '.$path;
        $index = $content ? ($sequence[$base] ?? 0) : 0;
        $sequence[$base] = $index + 1;
        request()->attributes->set('platform_shiply_steps', $sequence);
        $step = hash('sha256', $base.'|'.$index);
        $data = ['method' => $method, 'path' => $path, 'payload' => $payload, 'files' => $files, 'mode' => $connection->settings['mode']];
        $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
        $key = ['store_id' => $connection->store_id, 'environment' => config('platform_runtime.environment'), 'provider' => 'shiply', 'operation_id' => $operation, 'step_hash' => $step];
        $row = $central->transaction(function () use ($central, $key, $hash, $data, $connection) {
            $row = $central->table('platform_provider_calls')->where($key)->lockForUpdate()->first();
            if ($row) {
                if (! hash_equals($row->payload_hash, $hash) || (int) $row->connection_version !== (int) $connection->version) {
                    throw new TenantAccessDenied('shiply_operation_changed', 409);
                }

                return $row;
            }
            $id = (string) Str::uuid();
            $central->table('platform_provider_calls')->insert($key + ['id' => $id, 'connection_id' => $connection->id, 'connection_version' => $connection->version, 'payload_hash' => $hash,
                'encrypted_request' => Crypt::encryptString(json_encode($data, JSON_THROW_ON_ERROR)), 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);

            return $central->table('platform_provider_calls')->where('id', $id)->first();
        });
        if ($row->status === 'succeeded') {
            return json_decode(Crypt::decryptString($row->encrypted_result), true, flags: JSON_THROW_ON_ERROR);
        }
        if ($row->status !== 'pending') {
            throw new TenantAccessDenied('shiply_delivery_requires_review', 409);
        }
        $record = $central->table('platform_provider_calls')->where('id', $row->id)->where('status', 'pending');
        if ($record->update(['status' => 'sending', 'updated_at' => now()]) !== 1) {
            throw new TenantAccessDenied('shiply_delivery_requires_review', 409);
        }
        try {
            $result = $send();
            if ($create && ! empty($result['parcel_code'])) {
                $this->claim((string) $result['parcel_code'], $mode);
            }
            $central->table('platform_provider_calls')->where('id', $row->id)->update(['status' => 'succeeded', 'encrypted_result' => Crypt::encryptString(json_encode($result, JSON_THROW_ON_ERROR)), 'updated_at' => now()]);

            return $result;
        } catch (\Throwable $error) {
            $central->table('platform_provider_calls')->where('id', $row->id)->update(['status' => 'unknown', 'updated_at' => now()]);
            throw new TenantAccessDenied('shiply_delivery_requires_review', 409);
        }
    }
}
