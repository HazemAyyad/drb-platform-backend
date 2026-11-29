<?php

namespace App\Console\Commands;

use App\Services\Platform\ExistingEmployeeIdentity;
use Illuminate\Console\Command;

class PlatformLinkEmployee extends Command
{
    protected $signature = 'platform:employee-link {store} {user} {--email=} {--force : Apply the reviewed link; otherwise preview only}';

    protected $description = 'Link an existing employee from a claimed tenant copy without changing local credentials or permissions.';

    public function handle(ExistingEmployeeIdentity $identities): int
    {
        if (config('platform.mode') !== 'platform' || ! ctype_digit((string) $this->argument('user'))) {
            $this->error('Explicit platform store and local employee identity required.');

            return self::FAILURE;
        }
        $result = $identities->link((string) $this->argument('store'), (int) $this->argument('user'),
            (string) $this->option('email'), (bool) $this->option('force'));
        $this->line(json_encode($result, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
