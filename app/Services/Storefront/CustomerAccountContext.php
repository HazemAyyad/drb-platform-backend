<?php

namespace App\Services\Storefront;

use App\Models\User;

/** Set only after tenant session and active account links have been verified. */
final class CustomerAccountContext
{
    private ?int $userId = null;

    private string $role = 'customer';

    private bool $approvedWholesale = false;

    public function select(int $userId, string $role, bool $approvedWholesale = false): void
    {
        if (! in_array($role, ['customer', 'seller'], true)) {
            throw new \LogicException('Invalid verified storefront role.');
        }
        $this->userId = $userId;
        $this->role = $role;
        $this->approvedWholesale = $approvedWholesale;
    }

    public function roleFor(User $actor): string
    {
        if ($this->userId !== null && $this->userId !== (int) $actor->id) {
            throw new \LogicException('Storefront account actor mismatch.');
        }

        return $this->role;
    }

    public function priceContext(): string
    {
        return $this->role === 'seller' ? 'wholesale' : 'retail';
    }

    public function approvedWholesale(): bool
    {
        return $this->approvedWholesale;
    }

    public function audienceRole(): string
    {
        return $this->userId === null ? 'guest' : $this->role;
    }

    public function clear(): void
    {
        $this->userId = null;
        $this->role = 'customer';
        $this->approvedWholesale = false;
    }
}
