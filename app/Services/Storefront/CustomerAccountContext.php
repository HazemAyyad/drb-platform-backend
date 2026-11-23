<?php

namespace App\Services\Storefront;

use App\Models\User;

/** Set only after tenant session and active account links have been verified. */
final class CustomerAccountContext
{
    private ?int $userId = null;
    private string $role = 'customer';

    public function select(int $userId, string $role): void
    {
        if (! in_array($role, ['customer', 'seller'], true)) {
            throw new \LogicException('Invalid verified storefront role.');
        }
        $this->userId = $userId;
        $this->role = $role;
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

    public function clear(): void
    {
        $this->userId = null;
        $this->role = 'customer';
    }
}
