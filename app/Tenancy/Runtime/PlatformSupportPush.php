<?php

namespace App\Tenancy\Runtime;

use App\Models\SupportConversation;
use App\Models\SupportMessage;
use App\Models\User;
use App\Services\Storefront\CustomerSessions;
use App\Services\Support\SupportAccessService;

final class PlatformSupportPush
{
    public function created(SupportConversation $conversation, SupportMessage $message): void
    {
        if ($conversation->source !== SupportConversation::SOURCE_ONLINE_STORE) {
            return;
        }
        if ($message->sender_type === SupportMessage::SENDER_STORE_CUSTOMER) {
            $ids = User::whereIn('type', ['admin', 'employee'])->get()->filter(function (User $user) {
                return ! $user->is_blocked && ($user->type !== 'employee' || ($user->employee && ! $user->employee->is_suspended))
                    && app(SupportAccessService::class)->canManageStore($user);
            })->modelKeys();
            app(BusinessPushOutbox::class)->users('admin', $ids, 'رسالة جديدة من زبون', 'وصلتك رسالة جديدة في محادثات المتجر.', ['type' => 'store_support_message']);
        } elseif ($message->sender_type === SupportMessage::SENDER_SUPPORT) {
            $customer = User::find($conversation->requester_user_id);
            if (app(CustomerSessions::class)->eligible($customer)) {
                app(BusinessPushOutbox::class)->users('customer', [(int) $customer->id], 'رد جديد من المتجر', 'وصلتك رسالة جديدة في محادثتك مع المتجر.', ['type' => 'support_message']);
            }
        }
    }
}
