<?php

namespace Tests\Unit\Phase1;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DisposableAuditGuardTest extends TestCase
{
    #[DataProvider('unsafeEnvironments')]
    public function test_audit_refuses_unsafe_configuration_before_bootstrap(array $changes): void
    {
        $root = dirname(__DIR__, 3);
        $environment = array_merge([
            'SystemRoot' => (string) getenv('SystemRoot'),
            'PATH' => (string) getenv('PATH'),
            'APP_ENV' => 'testing', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => '33317',
            'DB_CONNECTION' => 'mysql',
            'DB_DATABASE' => 'retail_platform_phase1_test_guard',
            'RETAIL_DISPOSABLE_DB' => 'retail_platform_phase1_test_guard',
            'DATABASE_URL' => '', 'DB_URL' => '',
        ], $changes);
        $process = proc_open([PHP_BINARY, $root.'/ci/phase1-audit.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $environment);
        $this->assertIsResource($process);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(2, proc_close($process));
        $this->assertSame('', $output);
        $this->assertStringContainsString('Refusing audit', $error);
    }

    public static function unsafeEnvironments(): array
    {
        return [
            'production environment' => [['APP_ENV' => 'production']],
            'legacy database name' => [['DB_DATABASE' => 'doctor_bike', 'RETAIL_DISPOSABLE_DB' => 'doctor_bike']],
            'missing explicit consent marker' => [['RETAIL_DISPOSABLE_DB' => '']],
            'mismatched schema marker' => [['RETAIL_DISPOSABLE_DB' => 'retail_platform_phase1_test_other']],
            'remote host' => [['DB_HOST' => 'example.invalid']],
            'different driver' => [['DB_CONNECTION' => 'pgsql']],
            'URL connection override' => [['DATABASE_URL' => 'mysql://example.invalid/test']],
            'alternate URL override' => [['DB_URL' => 'mysql://example.invalid/test']],
        ];
    }
}
