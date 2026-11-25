<?php

namespace App\Tenancy\Runtime;

use App\Services\FirebaseService;
use App\Tenancy\Operations\OperationFailed;
use App\Tenancy\TenantContext;
use Kreait\Firebase\Contract\Messaging;

/** Prevent inherited code from loading legacy Firebase credentials in Platform. */
class PlatformFirebaseService extends FirebaseService
{
    public function __construct() {}

    public function messaging(): ?Messaging
    {
        return null;
    }

    protected function credentialsPath(): ?string
    {
        return null;
    }

    public function sendNotification(string $token, string $title, string $body, array $data = []): mixed
    {
        $context = app(TenantContext::class);
        if (! $context->active()) {
            throw new OperationFailed('push_store_context_required');
        }

        return app(PushRegistry::class)->queueToken($context->store()->id, $token, $title, $body, $data);
    }

    public function sendToTokenQuietly(string $token, string $title, string $body, array $data = []): mixed
    {
        try {
            return $this->sendNotification($token, $title, $body, $data);
        } catch (OperationFailed) {
            return null;
        }
    }
}
