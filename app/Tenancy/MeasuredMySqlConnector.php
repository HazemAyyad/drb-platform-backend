<?php

namespace App\Tenancy;

use Illuminate\Database\Connectors\MySqlConnector;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Log;

/** Count physical opens, including Laravel's own reconnect attempts. */
final class MeasuredMySqlConnector extends MySqlConnector
{
    protected function createPdoConnection($dsn, $username, #[\SensitiveParameter] $password, $options)
    {
        $opened = false;
        try {
            $pdo = parent::createPdoConnection($dsn, $username, $password, $options);
            $opened = true;

            return $pdo;
        } finally {
            if (app()->bound('request')) {
                $attributes = request()->attributes;
                $key = $opened ? '_mysql_opens' : '_mysql_failures';
                $attributes->set($key, $attributes->getInt($key) + 1);
            }
        }
    }

    public static function report(RequestHandled $event): void
    {
        $request = $event->request;
        $opens = $request->attributes->getInt('_mysql_opens');
        $failed = $request->attributes->getInt('_mysql_failures');
        $start = $request->server->get('REQUEST_TIME_FLOAT');
        $elapsed = is_numeric($start) ? max(0, round((microtime(true) - (float) $start) * 1000, 1)) : null;
        if (! $opens && ! $failed) {
            return;
        }
        $sample = (int) config('platform.connection_sample_percent', 1);
        $always = $failed || $opens > 2 || $elapsed >= 1000 || $event->response->getStatusCode() >= 500;
        if (! $always && mt_rand(1, 100) > $sample) {
            return;
        }
        try {
            // Route templates only. Never record signed paths, headers or SQL.
            $metrics = [
                'method' => $request->method(),
                'route' => $request->route()?->uri() ?? match (true) {
                    $request->is('iclock/*', 'public/iclock/*') => 'iclock/{action}',
                    $request->is('api/platform-media/*') => 'api/platform-media/{file}',
                    default => 'unmatched',
                },
                'status' => $event->response->getStatusCode(),
                'opens' => $opens, 'failed' => $failed,
                'sample_percent' => $always ? 100 : $sample,
                'duration_ms' => $elapsed,
            ];
            Log::channel('platform_metrics')->info('platform.mysql_connections', $metrics);
        } catch (\Throwable) {
            // Diagnostics cannot break a completed request.
        }
    }
}
