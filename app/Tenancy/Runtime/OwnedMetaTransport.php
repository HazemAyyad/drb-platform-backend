<?php

namespace App\Tenancy\Runtime;

use App\Models\SocialConversation;
use App\Tenancy\Operations\OperationFailed;
use App\Tenancy\TenantContext;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/** Page-scoped HTTP plus durable send receipts; unknown delivery is never resent. */
final class OwnedMetaTransport
{
    public static function settings(): array
    {
        return app(IntegrationConnections::class)->require(app(TenantContext::class)->store()->id, 'meta');
    }

    public static function endpoint(string $path): string
    {
        return 'https://graph.facebook.com/'.(self::settings()['api_version'] ?? 'v25.0').'/'.ltrim($path, '/');
    }

    public function get(string $url, array $query = []): Response
    {
        $prefix = self::endpoint('');
        if (! str_starts_with($url, $prefix) || ! preg_match('/^[0-9]{1,64}$/D', substr($url, strlen($prefix)))
            || array_diff(array_keys($query), ['fields']) || ! in_array($query['fields'] ?? '', ['name,username,profile_pic', 'first_name,last_name,profile_pic'], true)) {
            throw new OperationFailed('meta_profile_endpoint_required');
        }

        return Http::withToken(self::settings()['page_access_token'])->acceptJson()->timeout(4)->withoutRedirecting()->get($url, $query);
    }

    public function post(string $url, array $payload): Response
    {
        $settings = self::settings();
        if ($url !== self::endpoint($settings['page_id'].'/messages') || ! config('platform_runtime.meta_writes_enabled')) {
            throw new OperationFailed('meta_send_not_activated');
        }
        $recipient = $payload['recipient']['id'] ?? null;
        $mediaUrl = $payload['message']['attachment']['payload']['url'] ?? null;
        $mediaReference = is_string($mediaUrl) ? app(\App\Services\Platform\MetaMedia::class)->reference($mediaUrl) : null;
        if ($mediaUrl !== null && ! $mediaReference) {
            throw new OperationFailed('meta_owned_media_required');
        }
        if (! is_string($recipient) || ! preg_match('/^[0-9]{1,64}$/D', $recipient)
            || ! SocialConversation::whereIn('channel', ['facebook', 'instagram'])->whereHas('contact', fn ($q) => $q->where('external_id', $recipient))->exists()) {
            throw new OperationFailed('meta_conversation_required');
        }
        $operation = strtolower((string) request()->header('X-Operation-ID'));
        if (! Str::isUuid($operation)) {
            throw new OperationFailed('meta_operation_required');
        }
        $store = app(TenantContext::class)->store();
        $db = DB::connection('platform');
        $connection = $db->table('platform_integration_connections')->where(['store_id' => $store->id, 'environment' => config('platform_runtime.environment'), 'provider' => 'meta', 'enabled' => true])->first();
        if (! $connection || $db->transactionLevel() !== 0
            || json_decode(Crypt::decryptString($connection->encrypted_settings), true, flags: JSON_THROW_ON_ERROR) !== $settings) {
            throw new OperationFailed('meta_durable_connection_required');
        }
        $step = (int) request()->attributes->get('platform_meta_step', 0);
        request()->attributes->set('platform_meta_step', $step + 1);
        $material = json_encode(['url' => $url, 'payload' => $payload], JSON_THROW_ON_ERROR);
        $hashPayload = $payload;
        if ($mediaReference) $hashPayload['message']['attachment']['payload']['url'] = $mediaReference;
        $payloadHash = hash('sha256', json_encode(['url' => $url, 'payload' => $hashPayload], JSON_THROW_ON_ERROR));
        $key = ['store_id' => $store->id, 'environment' => config('platform_runtime.environment'), 'provider' => 'meta', 'operation_id' => $operation, 'step_hash' => hash('sha256', 'post:'.$step)];
        $receipt = $db->transaction(function () use ($db, $key, $connection, $material, $payloadHash) {
            $db->table('platform_provider_calls')->insertOrIgnore($key + ['id' => (string) Str::uuid(), 'connection_id' => $connection->id,
                'connection_version' => $connection->version, 'payload_hash' => $payloadHash, 'encrypted_request' => Crypt::encryptString($material),
                'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
            $row = $db->table('platform_provider_calls')->where($key)->lockForUpdate()->first();
            if (! $row || $row->connection_id !== $connection->id || (int) $row->connection_version !== (int) $connection->version
                || ! hash_equals($row->payload_hash, $payloadHash)) {
                throw new OperationFailed('meta_operation_conflict');
            }
            if ($row->status !== 'pending' && $row->status !== 'succeeded') {
                throw new OperationFailed('meta_delivery_unknown');
            }
            if ($row->status === 'pending') {
                $db->table('platform_provider_calls')->where('id', $row->id)->update(['status' => 'sending', 'updated_at' => now()]);
            }

            return $row;
        });
        if ($receipt->status === 'succeeded') {
            $result = json_decode(Crypt::decryptString($receipt->encrypted_result), true, flags: JSON_THROW_ON_ERROR);

            return new Response(new PsrResponse($result['status'], ['Content-Type' => 'application/json'], $result['body']));
        }
        try {
            $response = Http::withToken($settings['page_access_token'])->acceptJson()->asJson()->connectTimeout(5)->timeout(20)->withoutRedirecting()->post($url, $payload);
            if (strlen($response->body()) > 1048576) {
                throw new OperationFailed('meta_receipt_too_large');
            }
            if ($response->successful() && (! is_string($response->json('message_id')) || $response->json('message_id') === ''
                || strlen($response->json('message_id')) > 255
                || $response->json('recipient_id') !== null && (string) $response->json('recipient_id') !== $recipient)) {
                throw new OperationFailed('meta_acknowledgement_invalid');
            }
            $result = Crypt::encryptString(json_encode(['status' => $response->status(), 'body' => $response->body()], JSON_THROW_ON_ERROR));
            $db->table('platform_provider_calls')->where('id', $receipt->id)->where('status', 'sending')->update(['status' => 'succeeded', 'encrypted_result' => $result, 'updated_at' => now()]);

            return $response;
        } catch (\Throwable) {
            $db->table('platform_provider_calls')->where('id', $receipt->id)->where('status', 'sending')->update(['status' => 'unknown', 'updated_at' => now()]);
            throw new OperationFailed('meta_delivery_unknown');
        }
    }
}
