<?php

namespace App\Tenancy;

use App\Models\Platform\Store;
use App\Models\Platform\StoreAccessToken;
use App\Models\Platform\StoreMembership;
use LogicException;

final class TenantContext
{
    private ?Store $store = null;

    private ?StoreMembership $membership = null;

    private ?StoreAccessToken $token = null;

    public function activate(Store $store, StoreMembership $membership, StoreAccessToken $token): void
    {
        if ($this->active()) {
            throw new LogicException('A tenant context cannot be replaced before it is cleared.');
        }
        $this->store = $store;
        $this->membership = $membership;
        $this->token = $token;
    }

    public function active(): bool
    {
        return $this->store !== null;
    }

    public function activateOperation(Store $store): void
    {
        if ($this->active() || ! app()->runningInConsole()) {
            throw new LogicException('An isolated console operation is required.');
        }
        $this->store = $store;
    }

    public function store(): Store
    {
        return $this->store ?? throw new LogicException('Tenant context is required.');
    }

    public function membership(): StoreMembership
    {
        return $this->membership ?? throw new LogicException('Tenant context is required.');
    }

    public function token(): StoreAccessToken
    {
        return $this->token ?? throw new LogicException('Tenant context is required.');
    }

    public function connectionName(): string
    {
        return 'tenant_'.str_replace('-', '', $this->store()->id);
    }

    public function clear(): void
    {
        $this->store = null;
        $this->membership = null;
        $this->token = null;
    }
}
