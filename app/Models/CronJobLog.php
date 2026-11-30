<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CronJobLog extends Model
{
    protected static function booted(): void
    {
        // Internal reminder receipts share the journal transaction, but are not
        // scheduled jobs and must not appear in the original log screens.
        static::addGlobalScope('visible_cron_jobs', function ($query): void {
            if (config('platform.mode') === 'platform') {
                $query->where(fn ($visible) => $visible->whereNull('command_name')
                    ->orWhere('command_name', '!=', 'platform.runtime.notification-marker'));
            }
        });
    }

    protected $table = 'cron_job_logs';

    protected $fillable = [
        'job_name',
        'command_name',
        'status',
        'started_at',
        'finished_at',
        'duration_seconds',
        'output',
        'error_message',
        'payload',
    ];

    protected $casts = [
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'payload' => 'array',
    ];
}
