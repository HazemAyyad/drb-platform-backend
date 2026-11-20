<?php

namespace App\Console\Commands;

use App\Models\Platform\PlatformUser;
use App\Services\Platform\PlatformAudit;
use App\Support\Platform\PlatformDatabase;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PlatformSupportWrite extends Command
{
    protected $signature = 'platform:support-write {user} {--revoke} {--force}';

    protected $description = 'Explicit operator grant/revocation of support write permission; invalidates API sessions';

    public function handle(): int
    {
        PlatformDatabase::assertConfigured();
        $user = PlatformUser::find($this->argument('user'));
        if (config('platform.mode') !== 'platform' || ! $this->option('force') || ! $user?->canManagePlatform()) {
            $this->error('An active Super Admin and explicit --force are required.');

            return self::FAILURE;
        }
        DB::connection('platform')->transaction(function () use ($user): void {
            $user->forceFill(['can_write_support' => ! $this->option('revoke')])->save();
            app(PlatformAudit::class)->record('support.write_permission_changed', $user, null, ['enabled' => $user->can_write_support]);
        });
        $this->info('Support permission updated; sign in again before starting support.');

        return self::SUCCESS;
    }
}
