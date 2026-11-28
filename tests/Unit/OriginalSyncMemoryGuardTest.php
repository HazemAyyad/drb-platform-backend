<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Support\OriginalSyncMemoryTestCase;

class OriginalSyncMemoryGuardTest extends OriginalSyncMemoryTestCase
{
    public function test_parity_fixture_refuses_persistent_drivers_and_sqlite_files_before_connecting(): void
    {
        foreach ([['driver' => 'mysql', 'database' => 'forbidden'], ['driver' => 'sqlite', 'database' => '/forbidden.sqlite']] as $config) {
            config()->set('database.connections.forbidden', $config);
            try {
                DB::connection('forbidden')->getPdo();
                $this->fail('A persistent connection was permitted.');
            } catch (LogicException $error) {
                $this->assertStringContainsString('Only SQLite :memory:', $error->getMessage());
            }
        }
        $this->assertSame(1, (int) DB::connection('sqlite')->scalar('select 1'));
    }
}
