<?php

namespace App\Services\Support;

use App\Models\SupportConversation;
use App\Models\SupportMessage;
use App\Models\User;
use App\Services\MediaUploadService;
use App\Services\Platform\EmployeePrivateMedia;
use App\Tenancy\Runtime\PlatformSupportPush;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class SupportMessageManager
{
    /**
     * @param  list<UploadedFile>  $attachments
     */
    public function create(
        SupportConversation $conversation,
        Authenticatable $actor,
        string $senderType,
        ?string $body,
        array $attachments = [],
        ?string $clientMessageId = null,
        bool $platformCustomerText = false,
        bool $platformCustomerImage = false,
        bool $platformSupportText = false,
        bool $platformEmployee = false,
        bool $platformSupportImage = false,
        string $platformMediaType = 'image',
    ): SupportMessage {
        if (! in_array($platformMediaType, ['image', 'video', 'audio', 'document'], true)) {
            throw new \LogicException('Unsupported private customer media type.');
        }
        $platformCustomer = $platformCustomerText || $platformCustomerImage;
        if ($platformSupportImage && ($platformCustomer || $platformSupportText || $platformEmployee || $attachments !== []
            || $senderType !== SupportMessage::SENDER_SUPPORT || ! $actor instanceof User
            || $conversation->source !== SupportConversation::SOURCE_ONLINE_STORE
            || ! app(SupportAccessService::class)->canManageStore($actor))) {
            throw new \LogicException('Unsupported platform staff image mode.');
        }
        if ($platformSupportText && ($platformCustomer || $attachments !== [] || $senderType !== SupportMessage::SENDER_SUPPORT)) {
            throw new \LogicException('Unsupported platform staff message mode.');
        }
        if ($platformEmployee && ($platformCustomer || $platformSupportText || ! $actor instanceof User
            || $conversation->source !== SupportConversation::SOURCE_EMPLOYEE
            || ! in_array($senderType, [SupportMessage::SENDER_EMPLOYEE, SupportMessage::SENDER_SUPPORT], true))) {
            throw new \LogicException('Unsupported platform employee message mode.');
        }
        $platform = $platformCustomer || $platformSupportText || $platformEmployee || $platformSupportImage;
        if (config('platform.mode') === 'platform' && ! $platform) {
            throw new \LogicException('Explicit platform message mode required.');
        }
        if (($platformCustomerText && $platformCustomerImage) || $platformCustomer && ($attachments !== [] || $senderType !== SupportMessage::SENDER_STORE_CUSTOMER)) {
            throw new \LogicException('Unsupported platform customer message mode.');
        }
        $relations = $platform ? [] : ['attachments', 'senderUser:id,name,profile_image_path', 'reactions.user:id,name'];
        if ($clientMessageId) {
            $existing = SupportMessage::query()
                ->where('support_conversation_id', $conversation->getKey())
                ->where('client_message_id', $clientMessageId)
                ->first();
            if ($existing) {
                if ((int) $existing->sender_user_id !== (int) $actor->getAuthIdentifier()
                    || ($platformCustomer && $existing->sender_type !== SupportMessage::SENDER_STORE_CUSTOMER)
                    || ($platformCustomerText && $existing->message_type !== SupportMessage::TYPE_TEXT)
                    || ($platformSupportText && ($existing->sender_type !== SupportMessage::SENDER_SUPPORT || $existing->message_type !== SupportMessage::TYPE_TEXT))
                    || ($platformSupportImage && ($existing->sender_type !== SupportMessage::SENDER_SUPPORT || $existing->message_type !== $platformMediaType))
                    || ($platformCustomerImage && $existing->message_type !== $platformMediaType)
                    || ($platformEmployee && ($existing->sender_type !== $senderType || ! $this->samePrivateAttachments($existing, $attachments)))
                    || trim((string) $existing->body) !== trim((string) $body)) {
                    throw ValidationException::withMessages([
                        'client_message_id' => ['The message identity is already used for different content.'],
                    ]);
                }

                return $existing->load($relations);
            }
        }

        $employeeId = (! $platform || $platformEmployee) && $actor instanceof User ? $actor->employee?->id : null;
        $messageType = $platformCustomerImage || $platformSupportImage ? $platformMediaType : $this->messageType($attachments);
        if ($platformEmployee && ($attachments[0] ?? null) instanceof UploadedFile) {
            $messageType = $this->privateAttachmentType((string) $attachments[0]->getMimeType());
        }
        $message = SupportMessage::query()->create([
            'support_conversation_id' => $conversation->getKey(),
            'client_message_id' => $clientMessageId,
            'sender_user_id' => $actor->getAuthIdentifier(),
            'sender_employee_id' => $employeeId,
            'sender_type' => $senderType,
            'message_type' => $messageType,
            'body' => filled($body) ? trim((string) $body) : null,
        ]);

        foreach ($attachments as $attachment) {
            if ($attachment instanceof UploadedFile) {
                $this->storeAttachment($conversation, $message, $attachment, $platformEmployee);
            }
        }

        $this->touchConversation($conversation, $message, $senderType,
            preserveRequesterUnread: $platformCustomer || $platformEmployee && $senderType === SupportMessage::SENDER_EMPLOYEE,
            preserveSupportUnread: $platformSupportText || $platformSupportImage || $platformEmployee && $senderType === SupportMessage::SENDER_SUPPORT);
        if ($platform && config('platform.mode') === 'platform') {
            app(PlatformSupportPush::class)->created($conversation, $message);
        }

        return $message->fresh($relations);
    }

    private function storeAttachment(
        SupportConversation $conversation,
        SupportMessage $message,
        UploadedFile $file,
        bool $platformEmployee = false,
    ): void {
        if ($platformEmployee) {
            $mimes = array_values(array_unique([...MediaUploadService::imageMimes(true),
                ...MediaUploadService::videoMimes(), ...MediaUploadService::audioMimes(),
                ...MediaUploadService::documentMimes(), 'text/plain']));
            $mime = $file->getMimeType();
            $size = $file->getSize();
            $name = app(MediaUploadService::class)->storePublic($file, 'SupportAttachments', $mimes);
            $message->attachments()->create(['disk' => 'tenant-private', 'path' => 'SupportAttachments/'.$name, 'url' => null,
                'original_name' => mb_substr(basename($file->getClientOriginalName()), 0, 255), 'mime_type' => $mime, 'size' => $size,
                'attachment_type' => $this->privateAttachmentType($mime)]);

            return;
        }
        $private = $conversation->source === SupportConversation::SOURCE_ONLINE_STORE;
        $disk = $private ? 'local' : 'public';
        $directory = $private
            ? 'support/private/'.$conversation->getKey()
            : 'support/attachments/'.$conversation->getKey();
        $extension = strtolower((string) ($file->getClientOriginalExtension() ?: $file->extension()));
        $filename = Str::uuid()->toString().($extension === '' ? '' : '.'.$extension);
        $path = $file->storeAs($directory, $filename, $disk);

        $message->attachments()->create([
            'disk' => $disk,
            'path' => $path,
            'url' => $private ? null : Storage::disk($disk)->url($path),
            'original_name' => $file->getClientOriginalName(),
            'mime_type' => $file->getMimeType(),
            'size' => (int) $file->getSize(),
            'attachment_type' => $this->attachmentType($file),
        ]);
    }

    private function samePrivateAttachments(SupportMessage $message, array $files): bool
    {
        $stored = $message->attachments()->orderBy('id')->get();
        if ($stored->count() !== count($files)) {
            return false;
        }
        foreach (array_values($files) as $index => $file) {
            $attachment = $stored[$index];
            if (! $file instanceof UploadedFile || $attachment->disk !== 'tenant-private'
                || ! str_starts_with($attachment->path, 'SupportAttachments/')) {
                return false;
            }
            $path = app(EmployeePrivateMedia::class)->path($attachment->path);
            if (! is_file($path) || ! hash_equals(hash_file('sha256', $path), hash_file('sha256', $file->getPathname()))) {
                return false;
            }
        }

        return true;
    }

    private function privateAttachmentType(string $mime): string
    {
        return match (true) {
            str_starts_with($mime, 'image/') => SupportMessage::TYPE_IMAGE,
            str_starts_with($mime, 'video/') => SupportMessage::TYPE_VIDEO,
            str_starts_with($mime, 'audio/') => SupportMessage::TYPE_AUDIO,
            default => SupportMessage::TYPE_DOCUMENT,
        };
    }

    private function touchConversation(
        SupportConversation $conversation,
        SupportMessage $message,
        string $senderType,
        bool $preserveRequesterUnread = false,
        bool $preserveSupportUnread = false,
    ): void {
        $supportSender = $senderType === SupportMessage::SENDER_SUPPORT;
        $now = now();
        $updates = [
            'last_message' => mb_substr(
                (string) ($message->body ?: $this->attachmentLabel($message->message_type)),
                0,
                500
            ),
            'last_message_at' => $now,
        ];

        if ($supportSender) {
            $updates['requester_unread_count'] = DB::raw('requester_unread_count + 1');
            if ($conversation->source === SupportConversation::SOURCE_EMPLOYEE) {
                $updates['employee_unread_count'] = DB::raw('employee_unread_count + 1');
            }
            if (! $preserveSupportUnread) {
                $updates['support_unread_count'] = 0;
            }
            $updates['last_support_message_at'] = $now;
            if (! $conversation->first_support_response_at) {
                $updates['first_support_response_at'] = $now;
            }
        } else {
            $updates['support_unread_count'] = DB::raw('support_unread_count + 1');
            if (! $preserveRequesterUnread) {
                $updates['requester_unread_count'] = 0;
            }
            if ($conversation->source === SupportConversation::SOURCE_EMPLOYEE) {
                $updates['employee_unread_count'] = 0;
            }
            $updates['last_requester_message_at'] = $now;
        }

        $conversation->update($updates);
    }

    /** @param list<UploadedFile> $attachments */
    private function messageType(array $attachments): string
    {
        $first = $attachments[0] ?? null;

        return $first instanceof UploadedFile ? $this->attachmentType($first) : SupportMessage::TYPE_TEXT;
    }

    private function attachmentType(UploadedFile $file): string
    {
        $mime = (string) $file->getMimeType();
        $extension = strtolower((string) ($file->getClientOriginalExtension() ?: $file->extension()));

        return match (true) {
            in_array($extension, ['jpg', 'jpeg', 'png', 'webp', 'heic', 'heif'], true) => SupportMessage::TYPE_IMAGE,
            in_array($extension, ['mp3', 'm4a', 'aac', 'ogg', 'wav'], true) => SupportMessage::TYPE_AUDIO,
            in_array($extension, ['mp4', 'mov', 'webm', '3gp', 'm4v', 'avi'], true) => SupportMessage::TYPE_VIDEO,
            str_starts_with($mime, 'image/') => SupportMessage::TYPE_IMAGE,
            str_starts_with($mime, 'audio/') => SupportMessage::TYPE_AUDIO,
            str_starts_with($mime, 'video/') => SupportMessage::TYPE_VIDEO,
            default => SupportMessage::TYPE_DOCUMENT,
        };
    }

    private function attachmentLabel(string $type): string
    {
        return match ($type) {
            SupportMessage::TYPE_IMAGE => 'أرسل صورة',
            SupportMessage::TYPE_VIDEO => 'أرسل فيديو',
            SupportMessage::TYPE_AUDIO => 'أرسل تسجيل صوتي',
            SupportMessage::TYPE_DOCUMENT => 'أرسل ملف',
            default => 'رسالة دعم',
        };
    }
}
