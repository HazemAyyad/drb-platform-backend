<?php

namespace Tests\Support;

use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Tests\TestCase;

/** Behavioral parity tests for imported services, with no persistent DB driver. */
abstract class OriginalSyncMemoryTestCase extends TestCase
{
    public function createApplication(): Application
    {
        if (getenv('RETAIL_PHASE8_MEMORY_TESTS') !== '1' || getenv('PLATFORM_DB_DATABASE') !== ':memory:') {
            $this->markTestSkipped('Use the explicit original-sync RAM configuration.');
        }
        $app = parent::createApplication();
        // These inherited contracts exercise legacy behavior, separately from
        // the real platform/tenant boundary regression suite. No operational
        // connector exists in this fixture, even if a test changes config.
        $app['config']->set('platform.mode', 'legacy');
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections', [
            'sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]);
        $manager = new class($app, $app['db.factory']) extends DatabaseManager
        {
            protected function makeConnection($name)
            {
                $config = $this->configuration($name);
                if (($config['driver'] ?? null) !== 'sqlite' || ($config['database'] ?? null) !== ':memory:'
                    || ! empty($config['url']) || isset($config['read']) || isset($config['write'])) {
                    throw new LogicException('Only SQLite :memory: is allowed before connector creation.');
                }

                return parent::makeConnection($name);
            }

            public function build(array $config)
            {
                throw new LogicException('Dynamic connections are unavailable in parity RAM tests.');
            }
        };
        $app->instance('db', $manager);
        DB::clearResolvedInstance('db');
        Model::setConnectionResolver($manager);
        Schema::clearResolvedInstance('db.schema');
        $app->forgetInstance('db.schema');
        Http::preventStrayRequests();

        return $app;
    }
}
