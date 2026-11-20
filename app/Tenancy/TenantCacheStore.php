<?php

namespace App\Tenancy;

use Closure;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Store;
use LogicException;

class TenantCacheStore implements LockProvider, Store
{
    public function __construct(private readonly Store $store, private readonly Closure $context) {}

    private function scope(): ?string
    {
        $context = ($this->context)();

        return $context->active() ? $context->store()->id : null;
    }

    private function key($key): string
    {
        $scope = $this->scope();

        return $scope === null ? (string) $key : 'tenant:'.$scope.':'.$key;
    }

    public function get($key)
    {
        return $this->store->get($this->key($key));
    }

    public function many(array $keys)
    {
        $values = $this->store->many(array_map($this->key(...), $keys));
        $result = [];
        foreach ($keys as $key) {
            $result[$key] = $values[$this->key($key)] ?? null;
        }

        return $result;
    }

    public function put($key, $value, $seconds)
    {
        return $this->store->put($this->key($key), $value, $seconds);
    }

    public function putMany(array $values, $seconds)
    {
        $mapped = [];
        foreach ($values as $key => $value) {
            $mapped[$this->key($key)] = $value;
        }

        return $this->store->putMany($mapped, $seconds);
    }

    public function add($key, $value, $seconds)
    {
        if (! method_exists($this->store, 'add')) {
            return (new Repository($this->store))->add($this->key($key), $value, $seconds);
        }

        return $this->store->add($this->key($key), $value, $seconds);
    }

    public function increment($key, $value = 1)
    {
        return $this->store->increment($this->key($key), $value);
    }

    public function decrement($key, $value = 1)
    {
        return $this->store->decrement($this->key($key), $value);
    }

    public function forever($key, $value)
    {
        return $this->store->forever($this->key($key), $value);
    }

    public function touch($key, $seconds)
    {
        return $this->store->touch($this->key($key), $seconds);
    }

    public function forget($key)
    {
        return $this->store->forget($this->key($key));
    }

    public function flush()
    {
        if ($this->scope() !== null) {
            throw new LogicException('Global cache flush is not allowed inside a tenant context.');
        }

        return $this->store->flush();
    }

    public function getPrefix()
    {
        return $this->store->getPrefix().($this->scope() === null ? '' : 'tenant:'.$this->scope().':');
    }

    public function lock($name, $seconds = 0, $owner = null)
    {
        if (! $this->store instanceof LockProvider) {
            throw new LogicException('This cache driver does not support locks.');
        }

        return new TenantCacheLock($this->store->lock($this->key($name), $seconds, $owner),
            $this->scope(), fn () => $this->scope());
    }

    public function restoreLock($name, $owner)
    {
        return $this->lock($name, 0, $owner);
    }
}
