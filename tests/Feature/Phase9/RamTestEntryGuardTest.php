<?php

namespace Tests\Feature\Phase9;

use LogicException;
use Tests\Support\Phase8MemoryTestCase;
use Tests\TestCase;

class RamTestEntryGuardTest extends Phase8MemoryTestCase
{
    public function test_unguarded_fixture_is_rejected_before_application_or_schema_setup(): void
    {
        $fixture = new class('unused') extends TestCase
        {
            public bool $bootAttempted = false;

            protected function refreshApplication(): void
            {
                $this->bootAttempted = true;
                throw new LogicException('An unguarded application must never boot.');
            }

            public function attemptSetup(): void
            {
                $this->setUp();
            }
        };
        try {
            $fixture->attemptSetup();
            $this->fail('The RAM entry must refuse an unguarded fixture.');
        } catch (LogicException $exception) {
            $this->assertSame('RAM-only configuration refuses tests without a guarded RAM fixture.', $exception->getMessage());
        }
        $this->assertFalse($fixture->bootAttempted);
    }
}
