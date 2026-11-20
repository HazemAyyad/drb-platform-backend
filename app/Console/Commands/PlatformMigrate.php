<?php

namespace App\Console\Commands;

use App\Support\Platform\PlatformDatabase;
use Illuminate\Console\Command;

class PlatformMigrate extends Command
{
    protected $signature = 'platform:migrate {--force : Confirm migration in production}';

    protected $description = 'Run only the central platform migrations on the explicit platform connection';

    public function handle(): int
    {
        PlatformDatabase::assertConfigured();

        return $this->call('migrate', [
            '--database' => 'platform',
            '--path' => 'database/platform-migrations',
            '--force' => $this->option('force'),
        ]);
    }
}
