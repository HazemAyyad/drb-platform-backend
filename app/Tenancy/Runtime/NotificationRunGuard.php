<?php

namespace App\Tenancy\Runtime;

use App\Tenancy\Operations\OperationFailed;

/** A caught outbox failure must still roll back a scheduled reminder's receipt. */
final class NotificationRunGuard
{
    private bool $active = false;

    private bool $failed = false;

    public function begin(): void
    {
        if ($this->active) {
            throw new OperationFailed('nested_notification_run_forbidden');
        }
        $this->active = true;
        $this->failed = false;
    }

    public function failed(): void
    {
        if ($this->active) {
            $this->failed = true;
        }
    }

    public function assertHealthy(): void
    {
        if ($this->failed) {
            throw new OperationFailed('runtime_notification_transaction_failed');
        }
    }

    public function end(): void
    {
        $this->active = false;
        $this->failed = false;
    }
}
