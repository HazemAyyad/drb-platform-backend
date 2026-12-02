<?php

namespace App\Services\Platform;

use App\Models\SupportConversation;
use App\Models\SupportMessage;
use App\Services\Storefront\CustomerImages;
use App\Tenancy\Operations\TenantFiles;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Staff capabilities for customer-owned chat images, without public files. */
final class CustomerSupportImages
{
    public static function upload(Request $request): bool
    {
        return $request->isMethod('post') && config('platform.storefront_support_enabled')
            && (bool) preg_match('~^api/platform-support/conversations/[1-9][0-9]{0,17}/messages$~D', $request->path());
    }

    public function attachments(SupportMessage $message): array
    {
        if (! config('platform.storefront_images_enabled')) {
            return [];
        }
        $conversation = SupportConversation::where('source', SupportConversation::SOURCE_ONLINE_STORE)
            ->findOrFail($message->support_conversation_id);

        return DB::table('online_store_customer_images')->where('store_uuid', app(TenantContext::class)->store()->id)
            ->where('user_id', $conversation->requester_user_id)->where('kind', 'support')
            ->where('support_conversation_id', $conversation->id)->where('support_message_id', $message->id)->limit(1)->get()
            ->map(function ($row) use ($message) {
                $relative = 'CustomerSupportImages/'.basename($row->path);

                return ['id' => (int) $message->id, 'type' => CustomerImages::mediaType($row->mime), 'original_name' => 'attachment.'.pathinfo($row->path, PATHINFO_EXTENSION),
                    'mime_type' => $row->mime, 'size' => (int) $row->bytes,
                    'url' => app(EmployeePrivateMedia::class)->url($relative), 'path' => ''];
            })->all();
    }

    public function path(string $relative): string
    {
        abort_unless(config('platform.storefront_images_enabled') && config('platform.storefront_support_enabled'), 404);
        abort_unless(preg_match('~^CustomerSupportImages/([a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12})\.(jpg|png|webp|pdf|txt|doc|docx|xls|xlsx|mp4|webm|mp3|m4a|aac|ogg|wav)$~D', $relative, $parts), 404);
        $row = DB::table('online_store_customer_images')->where('store_uuid', app(TenantContext::class)->store()->id)
            ->where('kind', 'support')->where('id', $parts[1])->first();
        abort_unless($row && $row->path === 'private/customer-images/'.$row->user_id.'/'.$parts[1].'.'.$parts[2], 404);
        $conversation = SupportConversation::where('source', SupportConversation::SOURCE_ONLINE_STORE)
            ->where('requester_user_id', $row->user_id)->findOrFail($row->support_conversation_id);
        $conversation->messages()->findOrFail($row->support_message_id);
        $path = app(TenantFiles::class)->path($row->path);
        abort_unless(is_file($path) && ! is_link($path) && filesize($path) === (int) $row->bytes
            && CustomerImages::canonicalMime((string) mime_content_type($path)) === CustomerImages::canonicalMime($row->mime) && hash_equals($row->sha256, hash_file('sha256', $path)), 404);

        return $path;
    }
}
