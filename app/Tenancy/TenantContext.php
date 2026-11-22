<?php

namespace App\Tenancy;

use App\Models\Platform\Store;
use App\Models\Platform\StoreAccessToken;
use App\Models\Platform\StoreMembership;
use App\Models\Platform\SupportAccessSession;
use App\Services\Platform\PlatformApiContext;
use LogicException;

final class TenantContext
{
    private ?Store $store = null;

    private ?StoreMembership $membership = null;

    private ?StoreAccessToken $token = null;

    private ?SupportAccessSession $support = null;

    private bool $storefrontReadOnly = false;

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

    public function activateStorefront(Store $store, bool $readOnly = true): void
    {
        if ($this->active()) {
            throw new LogicException('An active tenant context cannot be replaced.');
        }
        $this->store = $store;
        $this->storefrontReadOnly = $readOnly;
    }

    public function storefrontReadOnly(): bool
    {
        return $this->storefrontReadOnly;
    }

    public function activateOperation(Store $store): void
    {
        if ($this->active() || (! app()->runningInConsole() && ! app(PlatformApiContext::class)->user)) {
            throw new LogicException('An isolated console operation is required.');
        }
        $this->store = $store;
    }

    public function activateSupport(Store $store, SupportAccessSession $support, StoreAccessToken $token): void
    {
        if ($this->active()) {
            throw new LogicException('An active tenant context cannot be replaced.');
        }
        $this->store = $store;
        $this->support = $support;
        $this->token = $token;
    }

    public function support(): ?SupportAccessSession
    {
        return $this->support;
    }

    public function rateIdentity(): string
    {
        return $this->support ? 'support:'.$this->support->platform_user_id : (string) $this->membership()->tenant_user_id;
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
        $this->support = null;
        $this->storefrontReadOnly = false;
    }
}
