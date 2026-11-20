<?php

namespace App\Tenancy;

use Closure;
use Illuminate\Contracts\Cache\Lock;
use LogicException;

final class TenantCacheLock implements Lock
{
    public function __construct(private readonly Lock $lock, private readonly ?string $scope, private readonly Closure $currentScope) {}

    private function assertScope(): void
    {
        if (($this->currentScope)() !== $this->scope) {
            throw new LogicException('A lock cannot be used outside its original store context.');
        }
    }

    public function get($callback = null)
    {
        $this->assertScope();

        return $this->lock->get($callback);
    }

    public function block($seconds, $callback = null)
    {
        $this->assertScope();

        return $this->lock->block($seconds, $callback);
    }

    public function release()
    {
        $this->assertScope();

        return $this->lock->release();
    }

    public function owner()
    {
        $this->assertScope();

        return $this->lock->owner();
    }

    public function forceRelease()
    {
        $this->assertScope();
        $this->lock->forceRelease();
    }
}
