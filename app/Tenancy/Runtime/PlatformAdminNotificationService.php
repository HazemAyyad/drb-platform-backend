<?php

namespace App\Tenancy\Runtime;

use App\Models\AdminNotification;
use App\Models\User;
use App\Services\AdminNotificationService;

/** Reuse original inbox/policies, replace only legacy device lookup/delivery. */
class PlatformAdminNotificationService extends AdminNotificationService
{
    public function create(string $type, string $title, string $body, array $data = [], ?int $employeeId = null,
        ?string $relatedType = null, ?int $relatedId = null, bool $sendPush = true, ?int $recipientUserId = null): AdminNotification
    {
        try {
            return parent::create($type, $title, $body, $data, $employeeId, $relatedType, $relatedId, $sendPush, $recipientUserId);
        } catch (\Throwable $error) {
            app(NotificationRunGuard::class)->failed();
            throw $error;
        }
    }

    public function pushToAdminDevices(AdminNotification $notification): array
    {
        $query = User::where('type', 'admin')->where(fn ($q) => $q->where('is_blocked', false)->orWhereNull('is_blocked'));
        if ($notification->recipient_user_id !== null) {
            $query->whereKey($notification->recipient_user_id);
        }
        $policy = $this->notificationControl->policyFor($notification->type);
        if ($notification->recipient_user_id === null && $policy?->audience === 'selected_users') {
            $query->whereIn('id', $policy->recipient_user_ids ?: []);
        } elseif ($notification->recipient_user_id === null && $policy?->audience === 'roles') {
            $query->whereIn('development_role', $policy->recipient_roles ?: []);
        }
        $ids = $query->get()->filter(fn (User $user) => $user->isFullAdmin())->modelKeys();
        $queued = app(BusinessPushOutbox::class)->users('admin', $ids, $notification->title, $notification->body, $this->buildFcmDataPayload($notification));

        return ['sent' => 0, 'failed' => 0, 'token_count' => $queued, 'queued' => $queued];
    }

    public function pushToStoreUser(AdminNotification $notification, User $recipient): bool
    {
        return app(BusinessPushOutbox::class)->users('customer', [(int) $recipient->id], $notification->title, $notification->body, $this->buildFcmDataPayload($notification)) > 0;
    }
}
