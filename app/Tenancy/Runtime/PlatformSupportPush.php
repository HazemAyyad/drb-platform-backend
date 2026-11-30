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
        if ($conversation->source === SupportConversation::SOURCE_EMPLOYEE) {
            $this->employee($conversation, $message);

            return;
        }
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

    private function employee(SupportConversation $conversation, SupportMessage $message): void
    {
        $data = ['conversation_id' => (string) $conversation->id, 'source' => 'employee'];
        if ($message->sender_type === SupportMessage::SENDER_SUPPORT) {
            $employee = $conversation->employee;
            if ($employee && (int) $employee->user_id !== (int) $message->sender_user_id) {
                app(\App\Services\EmployeeNotificationService::class)->create($employee, 'support_message',
                    'رد جديد من الدعم الفني', 'وصلتك رسالة جديدة في محادثة الدعم الفني.', $data, 'support_conversation', $conversation->id);
            }

            return;
        }
        foreach (User::whereIn('type', ['admin', 'employee'])->get() as $user) {
            if ($user->is_blocked || (int) $user->id === (int) $message->sender_user_id
                || ! app(SupportAccessService::class)->canManageEmployee($user)) {
                continue;
            }
            if ($user->type === 'admin') {
                app(\App\Services\AdminNotificationService::class)->create('support_message', 'رسالة دعم فني جديدة',
                    'وصلتك رسالة جديدة من موظف المحل.', $data, $conversation->employee_id, 'support_conversation', $conversation->id,
                    recipientUserId: (int) $user->id);
            } elseif ($user->employee && ! $user->employee->is_suspended) {
                app(\App\Services\EmployeeNotificationService::class)->create($user->employee, 'support_message',
                    'رسالة دعم فني جديدة', 'وصلتك رسالة جديدة من موظف المحل.', $data, 'support_conversation', $conversation->id);
            }
        }
    }

    public function reaction(SupportConversation $conversation, SupportMessage $message, User $actor): void
    {
        if ($conversation->source !== SupportConversation::SOURCE_EMPLOYEE) {
            return;
        }
        $recipient = User::find($message->sender_user_id);
        if (! $recipient || $recipient->is_blocked || (int) $recipient->id === (int) $actor->id
            || ! app(SupportAccessService::class)->canAccess($recipient, $conversation)) {
            return;
        }
        $data = ['conversation_id' => (string) $conversation->id, 'source' => 'employee'];
        if ($recipient->type === 'admin') {
            app(\App\Services\AdminNotificationService::class)->create('support_message', 'تفاعل جديد على رسالتك',
                'تم التفاعل مع رسالتك في الدعم الفني.', $data, $conversation->employee_id, 'support_conversation', $conversation->id,
                recipientUserId: (int) $recipient->id);
        } elseif ($recipient->employee && ! $recipient->employee->is_suspended) {
            app(\App\Services\EmployeeNotificationService::class)->create($recipient->employee, 'support_message',
                'تفاعل جديد على رسالتك', 'تم التفاعل مع رسالتك في الدعم الفني.', $data, 'support_conversation', $conversation->id);
        }
    }
}
