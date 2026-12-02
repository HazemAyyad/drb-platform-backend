<?php

namespace App\Services\Storefront;

use App\Models\OnlineStore\OnlineStoreListing;
use App\Models\Platform\Store;
use App\Models\SupportConversation;
use App\Models\SupportMessage;
use App\Models\User;
use App\Services\OnlineStore\StorefrontCatalogService;
use App\Services\Support\SupportMessageManager;
use App\Services\Support\SupportPresenceService;
use App\Tenancy\Runtime\SupportRealtime;
use App\Tenancy\TenantAccessDenied;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

/** Customer transport. No broadcasts, external notifications or public file URLs. */
final class CustomerSupport
{
    public function __construct(private readonly SupportMessageManager $messages) {}

    public function index(User $actor, ?int $before): array
    {
        $rows = $this->owned($actor)->when($before, fn ($q) => $q->where('id', '<', $before))->orderByDesc('id')->limit(21)->get();

        return ['conversations' => $rows->take(20)->map(fn ($row) => $this->conversation($row))->values()->all(),
            'has_more' => $rows->count() > 20];
    }

    public function show(User $actor, int $id, ?int $before = null): array
    {
        $conversation = $this->owned($actor)->findOrFail($id);
        $rows = $conversation->messages()->when($before, fn ($q) => $q->where('id', '<', $before))->orderByDesc('id')->limit(41)->get();

        return ['conversation' => $this->conversation($conversation), 'typing' => app(SupportEngagement::class)->typing($conversation, 'support'),
            'messages' => $rows->take(40)->reverse()->map(fn ($row) => $this->message($row, $actor))->values()->all(),
            'has_more' => $rows->count() > 40];
    }

    public function create(Store $store, User $actor, array $data): array
    {
        $fingerprint = hash('sha256', json_encode([$data['context_type'], $data['listing_id'] ?? null, $data['message']], JSON_THROW_ON_ERROR));
        $requests = DB::table('online_store_customer_support_requests')->where('store_uuid', $store->id)->where('user_id', $actor->id);
        $existing = (clone $requests)->where('client_request_id', $data['client_message_id'])->lockForUpdate()->first();
        if ($existing) {
            if (! hash_equals($existing->fingerprint, $fingerprint)) {
                throw new TenantAccessDenied('support_request_changed', 409);
            }
            $conversation = $this->owned($actor)->findOrFail($existing->support_conversation_id);
            $message = $conversation->messages()->findOrFail($existing->support_message_id);

            return $this->receipt($conversation, $message, $actor, true) + ['resumed' => (bool) $existing->resumed];
        }

        [$conversation, $resumed] = $this->imageConversation($actor, $data['context_type'], $data['listing_id'] ?? null);
        $message = $this->messages->create($conversation, $actor, SupportMessage::SENDER_STORE_CUSTOMER,
            $data['message'], [], $data['client_message_id'], platformCustomerText: true);
        DB::table('online_store_customer_support_requests')->insert(['store_uuid' => $store->id, 'user_id' => $actor->id,
            'client_request_id' => $data['client_message_id'], 'fingerprint' => $fingerprint,
            'support_conversation_id' => $conversation->id, 'support_message_id' => $message->id, 'resumed' => $resumed,
            'created_at' => now(), 'updated_at' => now()]);
        app(SupportRealtime::class)->changed($store->id, (int) $actor->id);

        return $this->receipt($conversation->fresh(), $message, $actor, false) + ['resumed' => $resumed];
    }

    /** Shared original conversation authority for a first text or image. */
    public function imageConversation(User $actor, string $contextType, ?int $listingId): array
    {
        $listing = null;
        $snapshot = null;
        $conversation = null;
        if ($contextType === SupportConversation::CONTEXT_PRODUCT) {
            $listing = OnlineStoreListing::with('product')->findOrFail($listingId);
            abort_unless(app(StorefrontCatalogService::class)->isEligible($listing), 404);
            $snapshot = ['listing_id' => (int) $listing->id, 'name_ar' => mb_substr((string) ($listing->product->nameAr ?: $listing->product->nameEng), 0, 255)];
            $conversation = $this->owned($actor)->where('context_type', SupportConversation::CONTEXT_PRODUCT)
                ->where('online_store_listing_id', $listing->id)->whereIn('status', ['open', 'pending'])->latest('id')->lockForUpdate()->first();
        }
        $resumed = $conversation !== null;
        $this->assertSendRate($actor);
        if (! $conversation) {
            if ($this->owned($actor)->whereIn('status', ['open', 'pending'])->count() >= 50) {
                throw new TenantAccessDenied('support_conversation_limit', 429);
            }
            $conversation = SupportConversation::create([
                'source' => SupportConversation::SOURCE_ONLINE_STORE, 'requester_user_id' => $actor->id,
                'created_by_user_id' => $actor->id, 'employee_id' => null, 'context_type' => $contextType,
                'online_store_listing_id' => $listing?->id, 'context_snapshot' => $snapshot,
                'subject' => $snapshot['name_ar'] ?? 'محادثة دعم عامة', 'status' => 'open', 'priority' => 'normal',
            ]);
        }

        return [$conversation, $resumed];
    }

    public function send(User $actor, int $id, array $data): array
    {
        $conversation = $this->owned($actor)->lockForUpdate()->findOrFail($id);
        $existing = $conversation->messages()->where('client_message_id', $data['client_message_id'])->first();
        if (! $existing) {
            if ($conversation->status === SupportConversation::STATUS_CLOSED) {
                throw new TenantAccessDenied('support_conversation_closed', 409);
            }
            $this->assertSendRate($actor);
        }
        $message = $this->messages->create($conversation, $actor, SupportMessage::SENDER_STORE_CUSTOMER,
            $data['message'], [], $data['client_message_id'], platformCustomerText: true);

        if (! $existing) {
            app(SupportRealtime::class)->changed(app(TenantContext::class)->store()->id, (int) $actor->id);
        }

        return $this->receipt($conversation->fresh(), $message, $actor, $existing !== null);
    }

    public function read(User $actor, int $id, int $lastSeen): array
    {
        $conversation = $this->owned($actor)->lockForUpdate()->findOrFail($id);
        $conversation->messages()->findOrFail($lastSeen);
        $conversation->messages()->where('sender_type', SupportMessage::SENDER_SUPPORT)->where('id', '<=', $lastSeen)
            ->whereNull('read_at')->update(['read_at' => now()]);
        // A response arriving after the viewed page remains unread.
        $unread = $conversation->messages()->where('sender_type', SupportMessage::SENDER_SUPPORT)->whereNull('read_at')->count();
        $conversation->update(['requester_unread_count' => $unread]);

        return ['conversation' => $this->conversation($conversation->fresh())];
    }

    private function receipt(SupportConversation $conversation, SupportMessage $message, User $actor, bool $replayed): array
    {
        return ['conversation' => $this->conversation($conversation), 'message' => $this->message($message, $actor), 'replayed' => $replayed];
    }

    public function imageReceipt(User $actor, int $conversationId, int $messageId, bool $replayed): array
    {
        $conversation = $this->owned($actor)->findOrFail($conversationId);

        return $this->receipt($conversation, $conversation->messages()->findOrFail($messageId), $actor, $replayed);
    }

    private function owned(User $actor)
    {
        return SupportConversation::where('source', SupportConversation::SOURCE_ONLINE_STORE)->where('requester_user_id', $actor->id);
    }

    private function assertSendRate(User $actor): void
    {
        if (SupportMessage::where('sender_user_id', $actor->id)->where('sender_type', SupportMessage::SENDER_STORE_CUSTOMER)
            ->where('created_at', '>=', now()->subMinute())->count() >= 30) {
            throw new TenantAccessDenied('support_message_rate_limited', 429);
        }
    }

    private function conversation(SupportConversation $row): array
    {
        $snapshot = $row->context_snapshot;
        $name = is_array($snapshot) ? ($snapshot['name_ar'] ?? $snapshot['name_eng'] ?? null) : null;

        return app(SupportPresenceService::class)->snapshot((int) $row->id) + ['id' => (int) $row->id, 'subject' => (string) $row->subject, 'status' => (string) $row->status,
            'context_type' => (string) $row->context_type, 'product_name' => is_string($name) ? mb_substr($name, 0, 255) : null,
            'last_message' => $row->last_message, 'last_message_at' => $row->last_message_at?->toIso8601String(),
            'unread_count' => (int) $row->requester_unread_count, 'created_at' => $row->created_at->toIso8601String()];
    }

    private function message(SupportMessage $row, User $actor): array
    {
        return app(SupportEngagement::class)->reactions($row, (int) $actor->id) + ['id' => (int) $row->id, 'conversation_id' => (int) $row->support_conversation_id,
            'images' => app(CustomerImages::class)->messageImages($actor, $row),
            'client_message_id' => $row->sender_type === SupportMessage::SENDER_STORE_CUSTOMER && (int) $row->sender_user_id === (int) $actor->id ? $row->client_message_id : null,
            'mine' => $row->sender_type === SupportMessage::SENDER_STORE_CUSTOMER && (int) $row->sender_user_id === (int) $actor->id,
            'message_type' => (string) $row->message_type, 'body' => $row->body, 'created_at' => $row->created_at->toIso8601String()];
    }
}
