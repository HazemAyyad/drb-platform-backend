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
        if (! $opens && ! $failed) {
            return;
        }
        $sample = (int) config('platform.connection_sample_percent', 1);
        if (! $failed && $opens <= 2 && mt_rand(1, 100) > $sample) {
            return;
        }
        try {
            // Route templates only. Never record signed paths, headers or SQL.
            Log::info('platform.mysql_connections', [
                'method' => $request->method(),
                'route' => $request->route()?->uri() ?? match (true) {
                    $request->is('iclock/*', 'public/iclock/*') => 'iclock/{action}',
                    $request->is('api/platform-media/*') => 'api/platform-media/{file}',
                    default => 'unmatched',
                },
                'status' => $event->response->getStatusCode(),
                'opens' => $opens, 'failed' => $failed,
                'sample_percent' => $failed || $opens > 2 ? 100 : $sample,
            ]);
        } catch (\Throwable) {
            // Diagnostics cannot break a completed request.
        }
    }
}
