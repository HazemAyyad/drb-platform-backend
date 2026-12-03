<?php

namespace App\Tenancy\Runtime;

use App\Models\AppSetting;
use App\Models\Platform\Store;
use App\Models\SocialMessage;
use App\Services\Meta\MetaMessagingService;
use App\Services\Meta\SocialIncomingNotificationService;
use App\Tenancy\Operations\OperationFailed;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;

/** Reads the existing page; never registers or replaces the original webhook. */
final class MetaConversationPoll
{
    private const MESSAGE_FIELDS = 'id,message,created_time,from,to,attachments';

    public function execute(Store $store): array
    {
        $prepared = app(RuntimeScope::class)->run($store, function () {
            $settings = OwnedMetaTransport::settings();
            if (($settings['receive_mode'] ?? null) !== 'poll') throw new OperationFailed('meta_poll_not_configured');
            $key = 'platform_meta_poll_'.hash('sha256', $settings['page_id'].'|'.($settings['instagram_business_account_id'] ?? ''));
            $stored = AppSetting::get($key, '{}');
            $state = json_decode($stored, true, flags: JSON_THROW_ON_ERROR);
            $state['baseline'] ??= now()->timestamp;
            $pages = [];
            foreach (['facebook' => 'MESSENGER', 'instagram' => 'INSTAGRAM'] as $channel => $platform) {
                if ($channel === 'instagram' && empty($settings['instagram_business_account_id'])) continue;
                $query = ['platform' => $platform, 'limit' => 20,
                    'fields' => 'id,participants,updated_time,messages.limit(50){'.self::MESSAGE_FIELDS.'}'];
                $pages[] = [$channel, $this->read($settings, $settings['page_id'].'/conversations', $query), null, 'head'];
                $cursor = $state['lists'][$channel] ?? null;
                if (is_string($cursor) && $cursor !== '' && strlen($cursor) <= 2048) {
                    $pages[] = [$channel, $this->read($settings, $settings['page_id'].'/conversations', $query + ['after' => $cursor]), null, 'list'];
                }
            }
            // One bounded backfill page per tick. Cursors are opaque parameters,
            // never provider-supplied URLs that could receive the page token.
            $tail = $this->nextTail($state);
            if ($tail) {
                [$channel, $conversation, $cursor] = $tail;
                $page = $this->read($settings, $conversation.'/messages', ['limit' => 50, 'fields' => self::MESSAGE_FIELDS, 'after' => $cursor]);
                $pages[] = [$channel, ['data' => [['id' => $conversation, 'messages' => $page]]], $conversation, 'tail'];
            }
            return compact('stored', 'state', 'pages', 'key', 'settings');
        });
        // Provider latency must not hold the shop's business-operation lock.
        // Revalidate both settings and cursor after acquiring it to reject stale reads.
        return app(\App\Tenancy\Operations\StoreOperationLock::class)->run($store->id,
            fn () => app(RuntimeScope::class)->run($store, function ($db) use ($store, $prepared) {
            ['stored' => $stored, 'state' => $state, 'pages' => $pages, 'key' => $key, 'settings' => $settings] = $prepared;
            if (AppSetting::get($key, '{}') !== $stored || OwnedMetaTransport::settings() !== $settings) throw new OperationFailed('meta_poll_state_changed');
            $guard = app(NotificationRunGuard::class);
            $guard->begin();
            try {
                return $db->transaction(function () use ($state, $pages, $key, $settings, $store, $guard) {
                    $next = $state;
                    $counts = ['imported' => 0, 'notified' => 0, 'duplicates' => 0];
                    $ids = [];
                    foreach ($pages as [, $page]) foreach (array_slice($page['data'] ?? [], 0, 20) as $thread) {
                        foreach (array_slice($thread['messages']['data'] ?? [], 0, 50) as $message) {
                            $mid = $message['id'] ?? null;
                            if (is_string($mid) && $mid !== '' && strlen($mid) <= 255) $ids[$mid] = true;
                        }
                    }
                    $known = [];
                    foreach (array_chunk(array_keys($ids), 500) as $chunk) {
                        foreach (SocialMessage::whereIn('meta_message_id', $chunk)->pluck('meta_message_id') as $mid) $known[$mid] = true;
                    }
                    foreach ($pages as [$channel, $page, $backfill, $kind]) {
                        if ($kind !== 'tail' && ($kind === 'list' || ! isset($state['lists'][$channel]))) {
                            $cursor = $this->after($page);
                            if ($cursor !== null) $next['lists'][$channel] = $cursor;
                            else unset($next['lists'][$channel]);
                        }
                        $ownId = $channel === 'instagram' ? $settings['instagram_business_account_id'] : $settings['page_id'];
                        foreach (array_slice($page['data'] ?? [], 0, 20) as $thread) {
                            $id = (string) ($thread['id'] ?? '');
                            if (! preg_match('/^[A-Za-z0-9_.:=-]{1,255}$/D', $id)) continue;
                            $messages = array_reverse(array_slice($thread['messages']['data'] ?? [], 0, 50));
                            foreach ($messages as $message) {
                                $mid = $message['id'] ?? null;
                                if (! is_string($mid) || $mid === '' || strlen($mid) > 255) continue;
                                if (isset($known[$mid])) { $counts['duplicates']++; continue; }
                                $from = (string) ($message['from']['id'] ?? '');
                                $to = array_map(fn ($target) => (string) ($target['id'] ?? ''), $message['to']['data'] ?? []);
                                $inbound = in_array($ownId, $to, true) && $from !== $ownId;
                                $outbound = $from === $ownId && count($to) === 1 && $to[0] !== $ownId;
                                $person = $inbound ? $from : ($to[0] ?? '');
                                if ((! $inbound && ! $outbound) || ! preg_match('/^[0-9]{1,64}$/D', $person)) continue;
                                try { $at = Carbon::parse($message['created_time'] ?? '')->timezone(config('app.timezone')); }
                                catch (\Throwable) { continue; }
                                if (empty($message['created_time'])) continue;
                                $service = app(MetaMessagingService::class);
                                $attachment = $message['attachments']['data'][0] ?? [];
                                $mime = (string) ($attachment['mime_type'] ?? '');
                                $url = $attachment['image_data']['url'] ?? $attachment['video_data']['url'] ?? $attachment['file_url'] ?? null;
                                $type = str_starts_with($mime, 'image/') ? 'image' : (str_starts_with($mime, 'video/') ? 'video' : (str_starts_with($mime, 'audio/') ? 'audio' : 'file'));
                                $event = ['sender' => ['id' => $person], 'recipient' => ['id' => $ownId], 'timestamp' => $at->getTimestampMs(),
                                    'platform_store_id' => $store->id, 'platform_account_id' => $ownId,
                                    'message' => ['mid' => $mid, 'text' => (string) ($message['message'] ?? '')]
                                        + ($url ? ['attachments' => [['type' => $type, 'payload' => ['url' => $url]]]] : [])];
                                $historical = $at->timestamp < $state['baseline'];
                                if ($inbound) {
                                    $saved = $service->saveIncoming($channel, $event, ['name' => (string) ($message['from']['name'] ?? '')], $historical);
                                    if ($saved && ! $historical) { app(SocialIncomingNotificationService::class)->notify($saved); $counts['notified']++; }
                                } else {
                                    $contact = $service->findOrCreateContact($channel, $person);
                                    $conversation = $contact->conversations()->latest('id')->first() ?? $service->findOrCreateConversation($contact);
                                    $saved = SocialMessage::create(['social_conversation_id' => $conversation->id, 'social_contact_id' => $contact->id,
                                        'channel' => $channel, 'external_sender_id' => $ownId, 'external_recipient_id' => $person, 'direction' => 'outbound',
                                        'message_type' => $url ? ($type === 'file' ? 'document' : $type) : 'text', 'body' => (string) ($message['message'] ?? ''),
                                        'media_url' => $url, 'meta_message_id' => $mid, 'meta_status' => 'accepted', 'status' => 'sent',
                                        'created_at' => $at, 'updated_at' => $at]);
                                    if (! $conversation->last_message_at || $at->gte($conversation->last_message_at)) $conversation->update(['last_message' => $saved->body, 'last_message_at' => $at]);
                                }
                                if ($saved) { $counts['imported']++; $known[$mid] = true; }
                            }
                            $after = $this->after($thread['messages'] ?? []);
                            if ($after !== null && ($backfill === $id || ! isset($next['tails'][$channel][$id]))) {
                                $next['tails'][$channel][$id] = $after;
                            } elseif ($backfill === $id) {
                                unset($next['tails'][$channel][$id]);
                            }
                        }
                    }
                    $guard->assertHealthy();
                    AppSetting::set($key, json_encode($next, JSON_THROW_ON_ERROR));

                    return $counts;
                });
            } finally { $guard->end(); }
        }));
    }

    private function read(array $settings, string $path, array $query): array
    {
        $response = Http::withToken($settings['page_access_token'])->acceptJson()->connectTimeout(2)->timeout(4)->withoutRedirecting()
            ->get(OwnedMetaTransport::endpoint($path), $query);
        if (! $response->successful() || strlen($response->body()) > 2097152 || ! is_array($response->json('data'))) throw new OperationFailed('meta_poll_unavailable');

        return $response->json();
    }

    private function nextTail(array $state): ?array
    {
        foreach (['facebook', 'instagram'] as $channel) {
            foreach ($state['tails'][$channel] ?? [] as $id => $cursor) {
                if (preg_match('/^[A-Za-z0-9_.:=-]{1,255}$/D', (string) $id) && is_string($cursor) && strlen($cursor) <= 2048) return [$channel, $id, $cursor];
            }
        }

        return null;
    }

    private function after(array $page): ?string
    {
        $cursor = $page['paging']['cursors']['after'] ?? null;

        return isset($page['paging']['next']) && is_string($cursor) && $cursor !== '' && strlen($cursor) <= 2048 ? $cursor : null;
    }
}
