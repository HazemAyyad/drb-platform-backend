<?php

namespace App\Support;

use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Reuse capability checks only on one active store connection per request. */
final class TaskSchema
{
    public static function hasTable(string $table): bool
    {
        return self::check($table, null);
    }

    public static function hasColumn(string $table, string $column): bool
    {
        return self::check($table, $column);
    }

    private static function check(string $table, ?string $column): bool
    {
        $read = fn () => $column === null ? Schema::hasTable($table) : Schema::hasColumn($table, $column);
        if (config('platform.mode') !== 'platform' || ! app(TenantContext::class)->active()) {
            return $read();
        }
        $attributes = request()->attributes;
        $key = '_schema:'.DB::getDefaultConnection().':'.DB::connection()->getDatabaseName().':'.$table.':'.$column;
        if (! $attributes->has($key)) {
            $attributes->set($key, $read());
        }

        return $attributes->getBoolean($key);
    }
}
