<?php

namespace App\Services\Platform;

use App\Http\Middleware\CheckPermission;
use App\Tenancy\Runtime\OwnedMetaTransport;
use App\Tenancy\TenantAccessDenied;
use Illuminate\Http\Request;

final class SocialWorkspace
{
    public static function definition(Request $request): ?bool
    {
        $route = $request->method().' '.$request->path();
        if (preg_match('~^GET api/social/(?:dashboard|products|link-preview|conversations|conversations/(?:facebook|instagram)/[1-9][0-9]{0,17})$~D', $route)) return false;
        if (preg_match('~^POST api/social/conversations/(?:facebook|instagram)/[1-9][0-9]{0,17}/(?:send|send-media|send-products|assign|tags|messages/[1-9][0-9]{0,17}/(?:resend|action|forward))$~D', $route)) return true;

        return null;
    }

    public function authorize(Request $request): void
    {
        $check = app(CheckPermission::class);
        if (self::definition($request) === null || $check->handle($request, fn () => response('', 204), 'Messages Section')->getStatusCode() !== 204
            || $check->handle($request, fn () => response('', 204), 'Social Center Facebook', 'Social Center Instagram')->getStatusCode() !== 204) {
            throw new TenantAccessDenied('social_permission_required');
        }
        if (in_array($request->input('channel'), ['whatsapp'], true)
            || $request->has('target_channel') && ! in_array($request->input('target_channel'), ['facebook', 'instagram'], true)) {
            throw new TenantAccessDenied('social_channel_not_activated');
        }
        OwnedMetaTransport::settings();
    }

    public static function upload(Request $request): bool
    {
        return self::definition($request) === true && str_ends_with($request->path(), '/send-media');
    }

    public static function failure(\Throwable $error): array
    {
        if (config('platform.mode') !== 'platform') return ['status' => 'error', 'message' => $error->getMessage()];
        $code = $error instanceof \App\Tenancy\Operations\OperationFailed ? $error->getMessage() : 'social_request_failed';
        $message = match ($code) {
            'meta_delivery_unknown' => 'تعذر تأكيد الإرسال. حدّث المحادثة قبل إعادة المحاولة.',
            'meta_operation_conflict' => 'تغيّرت بيانات الرسالة. راجع المحادثة قبل إرسال طلب جديد.',
            'meta_send_not_activated' => 'إرسال الرسائل لم يُفعّل لهذا المحل بعد.',
            'meta_owned_media_required', 'meta_media_not_supported', 'meta_remote_unavailable' => 'تعذر تجهيز المرفق من ملفات هذا المحل.',
            default => 'تعذر إكمال العملية. حدّث المحادثة وأعد المحاولة.',
        };

        return ['status' => 'error', 'code' => $code, 'message' => $message];
    }
}
