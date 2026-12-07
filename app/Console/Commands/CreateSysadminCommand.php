<?php

namespace App\Console\Commands;

use App\Models\PlayerStatistic;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

#[Signature('sysadmin:create {--name= : Full name of the system administrator} {--email= : Email address} {--password= : Password (min 8 characters)}')]
#[Description('Create a new System Operations Administrator (sysadmin) account or promote an existing user.')]
class CreateSysadminCommand extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $sysadminRole = Role::where('name', 'sysadmin')->first();

        if (! $sysadminRole) {
            $this->error('The sysadmin role does not exist. Run php artisan db:seed --class=RolesAndPermissionsSeeder first.');

            return self::FAILURE;
        }

        $name = $this->option('name') ?: $this->ask('Full name');
        $email = $this->option('email') ?: $this->ask('Email address');
        $password = $this->option('password') ?: $this->secret('Password (min 8 characters)');

        $validator = Validator::make(
            ['name' => $name, 'email' => $email, 'password' => $password],
            [
                'name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'email', 'max:255'],
                'password' => ['required', 'string', 'min:8'],
            ]
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $existingUser = User::where('email', $email)->first();

        if ($existingUser) {
            return $this->promoteExistingUser($existingUser, $sysadminRole);
        }

        $user = User::create([
            'name' => $name,
            'email' => $email,
            'password' => Hash::make($password),
            'account_status' => 'active',
            'email_verified_at' => now(),
        ]);

        PlayerStatistic::firstOrCreate(
            ['user_id' => $user->id],
            ['current_rating' => 1500.00]
        );

        $this->assignSysadminRole($user, $sysadminRole);

        $this->info("System Administrator (sysadmin) account created for {$email}.");

        return self::SUCCESS;
    }

    private function promoteExistingUser(User $user, Role $sysadminRole): int
    {
        $systemTenant = Tenant::where('slug', 'platform-admin')->first();

        $alreadySysadmin = $systemTenant && TenantUser::where([
            'tenant_id' => $systemTenant->id,
            'user_id' => $user->id,
            'role_id' => $sysadminRole->id,
        ])->exists();

        if ($alreadySysadmin) {
            $this->warn("User {$user->email} is already a System Administrator (sysadmin).");

            return self::SUCCESS;
        }

        if (! $this->option('no-interaction') && ! $this->confirm("User {$user->email} already exists. Grant sysadmin role?")) {
            return self::SUCCESS;
        }

        $this->assignSysadminRole($user, $sysadminRole);

        $this->info("User {$user->email} has been granted the sysadmin role.");

        return self::SUCCESS;
    }

    private function assignSysadminRole(User $user, Role $sysadminRole): void
    {
        $systemTenant = Tenant::firstOrCreate(
            ['slug' => 'platform-admin'],
            [
                'name' => 'CourtFlex Platform System',
                'business_email' => (string) config('mail.from.address', 'support@courtflex.online'),
                'status' => 'active',
            ]
        );

        TenantUser::updateOrCreate(
            [
                'tenant_id' => $systemTenant->id,
                'user_id' => $user->id,
            ],
            [
                'role_id' => $sysadminRole->id,
                'status' => 'active',
            ]
        );
    }
}
