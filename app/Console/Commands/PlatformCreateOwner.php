<?php

namespace App\Console\Commands;

use App\Models\Platform\Organization;
use App\Models\Platform\OrganizationMembership;
use App\Models\Platform\PlatformUser;
use App\Services\Platform\PlatformAudit;
use App\Support\Platform\PlatformDatabase;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PlatformCreateOwner extends Command
{
    protected $signature = 'platform:create-owner {email} {organization} {--name=}';

    protected $description = 'Create or link a central organization owner; never creates a tenant admin directly';

    public function handle(): int
    {
        PlatformDatabase::assertConfigured();
        if (config('platform.mode') !== 'platform') {
            return self::FAILURE;
        }
        $organization = Organization::where('status', 'active')->find($this->argument('organization'));
        $email = strtolower(trim($this->argument('email')));
        if (! $organization || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('Invalid active organization or email.');

            return self::FAILURE;
        }
        $user = PlatformUser::where('email', $email)->first();
        if ($user && ($user->is_super_admin || $user->status !== 'active')) {
            $this->error('Existing account is not an active owner account.');

            return self::FAILURE;
        }
        $password = $user ? null : $this->secret('New owner password (12+ characters)');
        if (! $user && (! is_string($password) || strlen($password) < 12)) {
            $this->error('A password with at least 12 characters is required.');

            return self::FAILURE;
        }
        DB::connection('platform')->transaction(function () use (&$user, $email, $password, $organization): void {
            $user ??= PlatformUser::create(['name' => $this->option('name') ?: $email, 'email' => $email, 'password' => $password, 'status' => 'active']);
            $membership = OrganizationMembership::firstOrCreate(['organization_id' => $organization->id, 'platform_user_id' => $user->id], ['role' => 'owner', 'status' => 'active']);
            app(PlatformAudit::class)->record('identity.organization_owner_linked', $membership);
        });
        $this->info('Owner UUID: '.$user->id);

        return self::SUCCESS;
    }
}
