<?php

use App\Mail\CourtFlexMail;
use App\Models\GeoLocation;
use App\Models\OwnerSignupCode;
use App\Models\PlayerProfile;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\Mail\EmailSettingsService;
use Database\Seeders\PlatformAdminSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
});

/**
 * A player sign-up taken through the emailed code, ready for its last step.
 */
function hardeningVerifiedRegistration(string $email, array $extra = []): string
{
    Mail::fake();
    app(EmailSettingsService::class)->save([
        'enabled' => true, 'host' => 'smtp.test', 'port' => 587, 'username' => '', 'encryption' => 'tls',
        'from_address' => 'no-reply@courtflex.test', 'from_name' => 'CourtFlex', 'verification_required' => true,
    ]);

    $token = (string) test()->postJson('/api/v1/auth/register/start', [
        'name' => 'Rhea Cruz', 'email' => $email, 'gender' => 'female', 'phone' => '',
        'password' => 'Password123!', 'password_confirmation' => 'Password123!', ...$extra,
    ])->assertCreated()->json('data.registration_token');

    preg_match('/\b(\d{6})\b/', Mail::sent(CourtFlexMail::class)->first()->lines[0], $code);
    test()->postJson('/api/v1/auth/register/verify', ['registration_token' => $token, 'code' => $code[1]])->assertOk();

    return $token;
}

test('an email typed with capitals signs in, the same as lower-case', function (): void {
    User::factory()->create(['email' => 'ben@example.test', 'password' => 'Password123!', 'account_status' => 'active']);

    $this->postJson('/api/v1/auth/login', ['email' => 'Ben@Example.TEST', 'password' => 'Password123!'])
        ->assertOk()->assertJsonPath('data.email', 'ben@example.test');
});

test('an account with an odd stored gender or staff role can still sign in and be read', function (): void {
    $player = User::factory()->create(['email' => 'cy@example.test', 'password' => 'Password123!', 'account_status' => 'active']);
    User::query()->whereKey($player->id)->update(['gender' => 'Male']);
    PlayerProfile::query()->create(['user_id' => $player->id, 'display_name' => 'Cy']);

    $this->postJson('/api/v1/auth/login', ['email' => 'cy@example.test', 'password' => 'Password123!'])
        ->assertOk()->assertJsonPath('data.gender', 'male')->assertJsonPath('data.needs_gender', false);

    User::query()->whereKey($player->id)->update(['gender' => 'other']);
    $this->actingAs($player->fresh())->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.gender', null)->assertJsonPath('data.needs_gender', true);

    $venue = Tenant::factory()->create(['status' => 'active']);
    $staff = User::factory()->create(['account_status' => 'active']);
    TenantUser::factory()->staff()->create(['tenant_id' => $venue->id, 'user_id' => $staff->id]);
    TenantUser::query()->where('user_id', $staff->id)->update(['staff_role' => 'cashier']);

    $this->actingAs($staff)->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.memberships.0.staff_role', 'frontdesk');
});

test('a retry after a lost "account created" answer gets the same answer, with one account', function (): void {
    $token = hardeningVerifiedRegistration('rhea@example.test');

    foreach (range(1, 2) as $attempt) {
        $this->postJson('/api/v1/auth/register/complete', ['registration_token' => $token, 'accept_terms' => true])
            ->assertCreated()
            ->assertJsonPath('data.created', true)
            ->assertJsonPath('data.email', 'rhea@example.test');
    }

    expect(User::query()->where('email', 'rhea@example.test')->count())->toBe(1);
});

test('public sign-up never grants a role the form does not offer', function (): void {
    $token = hardeningVerifiedRegistration('sneaky@example.test', ['role' => 'admin', 'global_roles' => ['admin', 'sysadmin'], 'account_status' => 'active', 'organizer_status' => 'approved']);
    $this->postJson('/api/v1/auth/register/complete', ['registration_token' => $token, 'accept_terms' => true, 'role' => 'sysadmin'])->assertCreated();

    $user = User::query()->where('email', 'sneaky@example.test')->firstOrFail();
    expect($user->isAdmin())->toBeFalse()
        ->and($user->isSysadmin())->toBeFalse()
        ->and($user->organizer_status)->toBeNull()
        ->and($user->tenantUsers()->count())->toBe(0);
});

test('a retry after a lost "venue created" answer says it is set up, with one venue and one trial', function (): void {
    $this->seed(PlatformAdminSeeder::class);
    $rows = [
        ['id' => 'ph', 'code' => 'PH', 'name' => 'Philippines', 'parent_id' => null, 'level' => 'country'],
        ['id' => 'reg', 'code' => '04', 'name' => 'Region', 'parent_id' => 'ph', 'level' => 'region'],
        ['id' => 'prov', 'code' => '0456', 'name' => 'Quezon', 'parent_id' => 'reg', 'level' => 'province'],
        ['id' => 'city', 'code' => '045621', 'name' => 'Mauban', 'parent_id' => 'prov', 'level' => 'city'],
        ['id' => 'brgy', 'code' => '045621001', 'name' => 'Poblacion', 'parent_id' => 'city', 'level' => 'barangay'],
    ];
    foreach ($rows as $row) {
        GeoLocation::create($row);
    }
    $code = OwnerSignupCode::query()->create([
        'name' => 'Ola Owner', 'email' => 'ola@example.test', 'code_hash' => bcrypt('123456'), 'attempts' => 0,
        'last_sent_at' => now(), 'expires_at' => now()->addMinutes(15), 'verified_at' => now(),
    ]);
    $payload = [
        'venue' => ['name' => 'Sunset Pickle Club', 'latitude' => 14.12, 'longitude' => 121.56, 'barangay_id' => 'brgy', 'address' => '12 Mabini Street', 'court_count' => 1, 'contact_phone' => '09171234567'],
        'courts' => ['indoor_outdoor' => 'outdoor', 'opens_at' => '06:00', 'closes_at' => '22:00', 'hourly_rate' => 300],
        'owner' => ['name' => 'Ola Owner', 'email' => 'ola@example.test', 'password' => 'Password123!', 'password_confirmation' => 'Password123!', 'verification_id' => (string) $code->id],
    ];

    $this->postJson('/api/v1/owner-signup', $payload)->assertCreated();
    auth()->guard('web')->logout();

    $this->postJson('/api/v1/owner-signup', $payload)
        ->assertConflict()
        ->assertJsonPath('message', 'Your venue is already set up. Sign in to continue.')
        ->assertJsonStructure(['errors' => ['already_created']]);

    expect(Tenant::query()->where('name', 'Sunset Pickle Club')->count())->toBe(1)
        ->and(TenantSubscription::query()->count())->toBe(1)
        ->and(User::query()->where('email', 'ola@example.test')->count())->toBe(1);
});

test('the integrity report lists accounts that could fail to sign in, and changes nothing', function (): void {
    $capitals = User::factory()->create(['account_status' => 'active']);
    User::query()->whereKey($capitals->id)->update(['email' => 'Mixed@Example.test', 'gender' => 'Female']);
    $fine = User::factory()->create(['email' => 'fine@example.test', 'gender' => 'male', 'account_status' => 'active']);
    $before = User::query()->orderBy('id')->get(['id', 'email', 'gender'])->toArray();

    expect(Artisan::call('auth:integrity-report', ['--json' => true]))->toBe(0);
    $report = json_decode(Artisan::output(), true);
    $found = collect($report['findings'])->keyBy('key');

    expect($found['email_not_normalized']['example_ids'])->toBe([$capitals->id])
        ->and($found['gender_unrecognized']['example_ids'])->toBe([$capitals->id])
        ->and($found['email_not_normalized']['example_ids'])->not->toContain($fine->id)
        ->and(json_encode($report))->not->toContain('Mixed@Example.test')
        ->and(User::query()->orderBy('id')->get(['id', 'email', 'gender'])->toArray())->toBe($before);
});

test('every answer carries a request id for tracing, and a bad incoming id is replaced', function (): void {
    $fresh = $this->postJson('/api/v1/auth/login', ['email' => 'nobody@example.test', 'password' => 'x'])->headers->get('X-Request-Id');
    expect($fresh)->toMatch('/^[0-9a-f-]{36}$/');

    $this->withHeader('X-Request-Id', 'edge-1234abcd')->getJson('/api/v1/me')->assertHeader('X-Request-Id', 'edge-1234abcd');
    expect($this->withHeader('X-Request-Id', "bad id\nInjected: line")->getJson('/api/v1/me')->headers->get('X-Request-Id'))
        ->toMatch('/^[0-9a-f-]{36}$/');
});
