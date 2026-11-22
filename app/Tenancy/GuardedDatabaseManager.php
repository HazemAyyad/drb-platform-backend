<?php

namespace App\Tenancy;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\QueryExecuted;
use LogicException;
use WeakMap;

class GuardedDatabaseManager extends DatabaseManager
{
    private ?WeakMap $guarded = null;

    public function listen($callback): void
    {
        // Registering an observer must not resolve the default operational DB.
        $this->app['events']->listen(QueryExecuted::class, $callback);
    }

    public function connection($name = null)
    {
        $name ??= $this->getDefaultConnection();
        $this->assertAllowed((string) $name);
        $connection = parent::connection($name);
        $this->guarded ??= new WeakMap;
        if (! isset($this->guarded[$connection])) {
            $connection->beforeExecuting(function ($query, $bindings, Connection $current): void {
                $this->assertAllowed($current->getName(), $current);
                $context = $this->app->make(TenantContext::class);
                if ($current->getName() !== 'platform' && $context->storefrontReadOnly()
                    && ! preg_match('/^\s*select\b/i', $query)) {
                    throw new LogicException('Public storefront SQL is read-only.');
                }
            });
            $this->guarded[$connection] = true;
        }

        return $connection;
    }

    public function build(array $config)
    {
        if ($this->app['config']->get('platform.mode') !== 'legacy') {
            throw new LogicException('Dynamic database connections are not allowed in platform mode.');
        }

        return parent::build($config);
    }

    public function reconnect($name = null)
    {
        $this->assertAllowed((string) ($name ?? $this->getDefaultConnection()));

        return parent::reconnect($name);
    }

    private function assertAllowed(string $name, ?Connection $connection = null): void
    {
        if ($this->app['config']->get('platform.mode') === 'legacy' || $name === 'platform') {
            return;
        }
        $context = $this->app->make(TenantContext::class);
        if (! $context->active() || $name !== $context->connectionName()
            || ($connection && $connection->getDatabaseName() !== $context->store()->database_name)) {
            throw new LogicException('Operational database access requires the matching tenant context.');
        }
    }
}
