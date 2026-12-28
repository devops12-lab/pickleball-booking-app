<?php

use App\Models\Booking;
use App\Models\Court;
use App\Models\DatabaseBackup;
use App\Models\PlayerStatistic;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
 // ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/**
 * Bearer-token headers for API tests.
 */
function apiToken(User $user, string $name): array
{
    return ['Authorization' => 'Bearer '.$user->createToken($name)->plainTextToken];
}

/**
 * Build a database backup record with sensible defaults for tests.
 *
 * @param  array<string, mixed>  $attributes
 */
function makeDatabaseBackup(array $attributes = []): DatabaseBackup
{
    return DatabaseBackup::create(array_merge([
        'filename' => 'database_backup_sqlite_manual_2026-01-01_00-00-00.sql',
        'original_filename' => null,
        'database_driver' => 'sqlite',
        'database_name' => 'in-memory',
        'backup_type' => 'manual',
        'storage_disk' => 'local',
        'storage_path' => 'database-backups/database_backup_sqlite_manual_2026-01-01_00-00-00.sql',
        'file_size' => 0,
        'checksum_sha256' => null,
        'status' => 'completed',
        'started_at' => now(),
        'completed_at' => now(),
        'duration_seconds' => 1,
        'metadata' => null,
    ], $attributes));
}

/**
 * Point the application at a throwaway, file based SQLite database.
 *
 * In-memory databases cannot be dumped or restored, so the backup feature
 * tests that exercise the real orchestration need a file based database.
 */
function useTemporaryFileDatabase(): string
{
    $path = tempnam(sys_get_temp_dir(), 'courtflex-backup-test-');

    config([
        'database.default' => 'sqlite',
        'database.connections.sqlite.database' => $path,
        'cache.default' => 'array',
    ]);

    DB::purge('sqlite');

    return $path;
}

/**
 * Create a platform Admin (`admin`) with platform-admin tenant link.
 *
 * Requires RolesAndPermissionsSeeder and PlatformAdminSeeder to be run first.
 */
function createSystemAdmin(string $email = 'admin@courtflex.test', string $name = 'CourtFlex Administrator'): User
{
    $admin = User::firstOrCreate(
        ['email' => $email],
        [
            'name' => $name,
            'password' => Hash::make('Password123!'),
            'account_status' => 'active',
            'email_verified_at' => now(),
        ]
    );

    PlayerStatistic::firstOrCreate(
        ['user_id' => $admin->id],
        ['current_rating' => 1500.00]
    );

    $adminRole = Role::where('name', 'admin')->firstOrFail();
    $systemTenant = Tenant::where('slug', 'platform-admin')->firstOrFail();

    TenantUser::firstOrCreate(
        [
            'tenant_id' => $systemTenant->id,
            'user_id' => $admin->id,
        ],
        [
            'role_id' => $adminRole->id,
            'status' => 'active',
        ]
    );

    return $admin;
}

/**
 * Create a System Admin (`sysadmin`) with platform-admin tenant link.
 */
function createSysadmin(string $email = 'sysadmin@courtflex.test', string $name = 'CourtFlex System Admin'): User
{
    $sysadmin = User::firstOrCreate(
        ['email' => $email],
        [
            'name' => $name,
            'password' => Hash::make('Password123!'),
            'account_status' => 'active',
            'email_verified_at' => now(),
        ]
    );

    $sysadminRole = Role::where('name', 'sysadmin')->firstOrFail();
    $systemTenant = Tenant::where('slug', 'platform-admin')->firstOrFail();

    TenantUser::firstOrCreate(
        [
            'tenant_id' => $systemTenant->id,
            'user_id' => $sysadmin->id,
        ],
        [
            'role_id' => $sysadminRole->id,
            'status' => 'active',
        ]
    );

    return $sysadmin;
}

/**
 * Resolve or create the System Admin (`sysadmin`) for database backup tests.
 */
function databaseBackupAdmin(): User
{
    return User::query()->where('email', 'sysadmin@courtflex.test')->first()
        ?? createSysadmin();
}

/**
 * Gives an outside organizer the confirmed court booking they need to host.
 *
 * @param  array<string, mixed>  $attributes
 */
function bookCourt(User $organizer, Court $court, DateTimeInterface|string $starts, DateTimeInterface|string $ends, array $attributes = []): Booking
{
    return Booking::factory()->create([
        'tenant_id' => $court->tenant_id,
        'court_id' => $court->id,
        'user_id' => $organizer->id,
        'status' => 'confirmed',
        'starts_at' => Carbon::parse($starts)->utc(),
        'ends_at' => Carbon::parse($ends)->utc(),
        ...$attributes,
    ]);
}
