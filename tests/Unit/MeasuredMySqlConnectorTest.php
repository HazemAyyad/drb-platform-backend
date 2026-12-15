<?php

namespace Tests\Unit;

use App\Tenancy\MeasuredMySqlConnector;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class MeasuredMySqlConnectorTest extends TestCase
{
    public function test_physical_opens_and_failures_are_counted_without_logging_private_paths(): void
    {
        $request = Request::create('/api/platform-media/private-signature/photo.jpg');
        $request->server->remove('REQUEST_TIME_FLOAT');
        $this->app->instance('request', $request);
        $connector = new MeasuredMySqlConnector();
        // Exercise the actual PDO factory without requiring a running database.
        $pdo = $connector->createConnection('sqlite::memory:', [], []);
        $pdo->query('select 1');
        $pdo->query('select 2');
        try {
            $connector->createConnection('nonexistent-driver:', [], []);
            $this->fail('A missing PDO driver should throw');
        } catch (\PDOException) {
            $this->assertSame(1, $request->attributes->getInt('_mysql_failures'));
        }
        $this->assertSame(1, $request->attributes->getInt('_mysql_opens'));
        Log::spy();
        Log::shouldReceive('channel')->with('platform_metrics')->andReturnSelf();
        MeasuredMySqlConnector::report(new RequestHandled($request, response('ok')));
        Log::shouldHaveReceived('info')->once()->with('platform.mysql_connections', [
            'method' => 'GET', 'route' => 'api/platform-media/{file}', 'status' => 200,
            'opens' => 1, 'failed' => 1, 'sample_percent' => 100, 'duration_ms' => null,
        ]);
    }
}
