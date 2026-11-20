<?php

namespace App\Console\Commands;

use App\Models\Platform\PlatformUser;
use App\Services\Platform\PlatformAudit;
use App\Support\Platform\PlatformDatabase;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class PlatformCreateAdmin extends Command
{
    protected $signature = 'platform:create-admin {email : Email of the new super administrator}';

    protected $description = 'Create a central super administrator using hidden password prompts';

    public function handle(PlatformAudit $audit): int
    {
        PlatformDatabase::assertConfigured();
        $email = strtolower(trim((string) $this->argument('email')));
        $name = $this->ask('Name');
        $password = $this->secret('Password');
        $confirmation = $this->secret('Confirm password');
        $validator = Validator::make(compact('email', 'name', 'password', 'confirmation'), [
            'email' => ['required', 'email', 'max:255', 'unique:platform.platform_users,email'],
            'name' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'min:12', 'max:72', 'same:confirmation'],
        ]);
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }
        DB::connection('platform')->transaction(function () use ($audit, $email, $name, $password): void {
            $user = PlatformUser::create(['email' => $email, 'name' => $name,
                'password' => $password, 'status' => 'active', 'is_super_admin' => true]);
            $audit->record('platform_admin.created', $user, after: ['email' => $email, 'name' => $name]);
        });
        $this->info('Central administrator created. No tenant account was created.');

        return self::SUCCESS;
    }
}
