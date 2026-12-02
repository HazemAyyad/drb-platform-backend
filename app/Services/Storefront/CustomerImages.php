<?php

namespace App\Services\Storefront;

use App\Models\Platform\Store;
use App\Models\SupportConversation;
use App\Models\SupportMessage;
use App\Models\User;
use App\Services\Support\SupportAccessService;
use App\Services\Support\SupportMessageManager;
use App\Tenancy\Operations\TenantFiles;
use App\Tenancy\TenantAccessDenied;
use App\Tenancy\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Tenant-private, owner-bound images; generated paths never become public URLs. */
final class CustomerImages
{
    private array $created = [];

    public const SUPPORT_EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp',
        'application/pdf' => 'pdf', 'text/plain' => 'txt', 'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'video/mp4' => 'mp4', 'video/webm' => 'webm', 'audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a',
        'audio/x-m4a' => 'm4a', 'audio/aac' => 'aac', 'audio/x-hx-aac' => 'aac', 'audio/ogg' => 'ogg', 'audio/wav' => 'wav', 'audio/x-wav' => 'wav'];

    public static function canonicalMime(string $mime): string
    {
        return match ($mime) {
            'application/mp4' => 'video/mp4', 'audio/x-wav' => 'audio/wav', 'audio/x-m4a' => 'audio/mp4', 'audio/x-hx-aac' => 'audio/aac', default => $mime
        };
    }

    public static function mediaType(string $mime): string
    {
        return match (strtok($mime, '/')) {
            'image' => 'image', 'video' => 'video', 'audio' => 'audio', default => 'document'
        };
    }

    public function reference(object $row): array
    {
        return ['id' => $row->id, 'kind' => $row->kind, 'mime' => $row->mime, 'bytes' => (int) $row->bytes, 'sha256' => $row->sha256,
            'width' => (int) $row->width, 'height' => (int) $row->height];
    }

    public function avatar(User $actor): ?array
    {
        if (! config('platform.storefront_images_enabled') || ! $actor->profile_image_path) {
            return null;
        }
        $row = DB::table('online_store_customer_images')->where('store_uuid', app(TenantContext::class)->store()->id)->where('user_id', $actor->id)->where('kind', 'avatar')->where('path', $actor->profile_image_path)->first();

        return $row ? $this->reference($row) : null;
    }

    public function messageImages(User $actor, SupportMessage $message): array
    {
        if (! config('platform.storefront_images_enabled')) {
            return [];
        }

        return DB::table('online_store_customer_images')->where('store_uuid', app(TenantContext::class)->store()->id)->where('user_id', $actor->id)->where('kind', 'support')->where('support_message_id', $message->id)->limit(1)->get()->map(fn ($row) => $this->reference($row))->all();
    }

    public function upload(Store $store, User $actor, UploadedFile $file, string $requestId, ?int $conversationId = null, ?string $body = null, bool $newSupport = false, ?int $listingId = null, ?User $supportActor = null): array
    {
        if (! config('platform.storefront_images_enabled')) {
            throw new TenantAccessDenied('customer_images_unavailable', 503);
        }
        $kind = $conversationId === null && ! $newSupport ? 'avatar' : 'support';
        if ($supportActor !== null && ($conversationId === null || $newSupport || $listingId !== null
            || ! app(SupportAccessService::class)->canManageStore($supportActor))) {
            throw new TenantAccessDenied('customer_support_permission_required');
        }
        $body = trim((string) $body);
        $conversation = $conversationId === null ? null : SupportConversation::where('source', SupportConversation::SOURCE_ONLINE_STORE)->where('requester_user_id', $actor->id)->lockForUpdate()->findOrFail($conversationId);
        $bytes = $file->getSize();
        $mime = self::canonicalMime((string) $file->getMimeType());
        $extensions = $kind === 'support' ? self::SUPPORT_EXTENSIONS : ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
        $isImage = str_starts_with((string) $mime, 'image/');
        $dimensions = $isImage && $file->isValid() ? @getimagesize($file->getRealPath()) : [0, 0];
        if (! $file->isValid() || ! is_int($bytes) || $bytes < 1 || $bytes > ($kind === 'support' ? 52428800 : 5242880)
            || ! isset($extensions[$mime]) || ! $dimensions
            || $isImage && ($dimensions[0] < 1 || $dimensions[1] < 1 || $dimensions[0] > 4096 || $dimensions[1] > 4096 || ($dimensions['mime'] ?? null) !== $mime)) {
            throw ValidationException::withMessages(['image' => ['أرسل صورة حتى 5 ميجابايت للحساب، أو مرفق محادثة مدعوم حتى 50 ميجابايت.']]);
        }
        $hash = hash_file('sha256', $file->getRealPath());
        $identity = [$kind, $conversationId, $body, $hash, $newSupport, $listingId];
        if ($supportActor !== null) {
            $identity[] = ['support_actor_id' => (int) $supportActor->id];
        }
        $fingerprint = hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
        $owned = DB::table('online_store_customer_images')->where('store_uuid', $store->id)->where('user_id', $actor->id);
        $prior = (clone $owned)->where('kind', $kind)->where('client_request_id', $requestId)->first();
        if ($prior) {
            if (! hash_equals($prior->fingerprint, $fingerprint)) {
                throw new TenantAccessDenied('customer_image_request_changed', 409);
            }

            return $this->receipt($actor, $prior, true);
        }
        if ($conversation && $conversation->status === SupportConversation::STATUS_CLOSED) {
            throw new TenantAccessDenied('support_conversation_closed', 409);
        }
        if ((clone $owned)->count() >= 100 || (int) (clone $owned)->sum('bytes') + $bytes > ($kind === 'support' ? 104857600 : 52428800) ||
            (clone $owned)->where('created_at', '>=', now()->subMinute())->count() >= 10) {
            throw new TenantAccessDenied('customer_image_limit', 429);
        }
        if ($conversation && $conversation->messages()->where('client_message_id', $requestId)->exists()) {
            throw new TenantAccessDenied('support_request_changed', 409);
        }
        if ($conversation && SupportMessage::where('sender_user_id', $supportActor?->id ?? $actor->id)
            ->where('sender_type', $supportActor ? SupportMessage::SENDER_SUPPORT : SupportMessage::SENDER_STORE_CUSTOMER)
            ->where('created_at', '>=', now()->subMinute())->count() >= 30) {
            throw new TenantAccessDenied('support_message_rate_limited', 429);
        }
        $resumed = false;
        if ($newSupport) {
            if (DB::table('online_store_customer_support_requests')->where('store_uuid', $store->id)->where('user_id', $actor->id)->where('client_request_id', $requestId)->exists()) {
                throw new TenantAccessDenied('support_request_changed', 409);
            }
            [$conversation,$resumed] = app(CustomerSupport::class)->imageConversation($actor, $listingId === null ? 'general' : 'product', $listingId);
            $conversationId = (int) $conversation->id;
        }
        $id = (string) Str::uuid();
        $relative = 'private/customer-images/'.$actor->id.'/'.$id.'.'.$extensions[$mime];
        $path = app(TenantFiles::class)->path($relative);
        $directory = dirname($path);
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new TenantAccessDenied('customer_image_storage_unavailable', 503);
        }
        $stream = @fopen($path, 'x+b');
        if ($stream === false) {
            throw new TenantAccessDenied('customer_image_storage_unavailable', 503);
        }
        $this->created[] = $path;
        try {
            if (fwrite($stream, file_get_contents($file->getRealPath())) !== $bytes) {
                throw new TenantAccessDenied('customer_image_storage_unavailable', 503);
            }
        } finally {
            fclose($stream);
        }
        $message = $conversation ? app(SupportMessageManager::class)->create($conversation, $supportActor ?? $actor,
            $supportActor ? SupportMessage::SENDER_SUPPORT : SupportMessage::SENDER_STORE_CUSTOMER, $body, [], $requestId,
            platformCustomerImage: $supportActor === null, platformSupportImage: $supportActor !== null, platformMediaType: self::mediaType($mime)) : null;
        DB::table('online_store_customer_images')->insert(['id' => $id, 'store_uuid' => $store->id, 'user_id' => $actor->id, 'kind' => $kind, 'client_request_id' => $requestId, 'fingerprint' => $fingerprint,
            'support_conversation_id' => $conversationId, 'support_message_id' => $message?->id, 'path' => $relative, 'mime' => $mime, 'bytes' => $bytes, 'sha256' => $hash, 'width' => $dimensions[0], 'height' => $dimensions[1], 'created_at' => now(), 'updated_at' => now()]);
        if ($newSupport) {
            DB::table('online_store_customer_support_requests')->insert(['store_uuid' => $store->id, 'user_id' => $actor->id, 'client_request_id' => $requestId, 'fingerprint' => $fingerprint, 'support_conversation_id' => $conversationId, 'support_message_id' => $message->id, 'resumed' => $resumed, 'created_at' => now(), 'updated_at' => now()]);
        }
        if ($kind === 'avatar') {
            $actor->forceFill(['profile_image_path' => $relative])->save();
        }

        return $this->receipt($actor, DB::table('online_store_customer_images')->where('id', $id)->first(), false);
    }

    private function receipt(User $actor, object $row, bool $replayed): array
    {
        if ($row->kind === 'support') {
            return app(CustomerSupport::class)->imageReceipt($actor, (int) $row->support_conversation_id, (int) $row->support_message_id, $replayed);
        }

        return ['image' => $this->reference($row), 'user' => app(CustomerSessions::class)->user($actor->fresh()), 'replayed' => $replayed];
    }

    public function content(Store $store, User $actor, string $id)
    {
        if (! config('platform.storefront_images_enabled')) {
            throw new TenantAccessDenied('customer_images_unavailable', 503);
        }
        $row = DB::table('online_store_customer_images')->where('store_uuid', $store->id)->where('user_id', $actor->id)->where('id', $id)->first();
        abort_unless($row, 404);
        abort_unless(in_array($row->kind, ['avatar', 'support'], true), 404);
        if ($row->kind === 'support' && ! config('platform.storefront_support_enabled')) {
            throw new TenantAccessDenied('customer_support_unavailable', 503);
        }
        abort_unless(preg_match('~^private/customer-images/'.$actor->id.'/[0-9a-f-]{36}\.(jpg|png|webp|pdf|txt|doc|docx|xls|xlsx|mp4|webm|mp3|m4a|aac|ogg|wav)$~D', $row->path), 404);
        if ($row->kind === 'support') {
            SupportConversation::where('source', SupportConversation::SOURCE_ONLINE_STORE)->where('requester_user_id', $actor->id)->findOrFail($row->support_conversation_id);
        }
        $path = app(TenantFiles::class)->path($row->path);
        abort_unless(is_file($path) && ! is_link($path) && filesize($path) === (int) $row->bytes && hash_equals($row->sha256, hash_file('sha256', $path)) && self::canonicalMime((string) mime_content_type($path)) === self::canonicalMime($row->mime), 404);

        return response()->file($path, ['Content-Type' => $row->mime, 'X-Content-Type-Options' => 'nosniff', 'X-Store-ID' => $store->id, 'X-Customer-ID' => (string) $actor->id, 'X-Image-ID' => $id, 'Cache-Control' => 'no-store, private', 'Content-Security-Policy' => "default-src 'none'; sandbox", 'Content-Disposition' => (self::mediaType($row->mime) === 'document' ? 'attachment' : 'inline').'; filename="'.basename($path).'"']);
    }

    public function rollbackFiles(): void
    {
        foreach ($this->created as $path) {
            if (is_file($path) && ! is_link($path)) {
                unlink($path);
            }
        }
        $this->created = [];
    }
}
