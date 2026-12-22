<?php

use App\Models\GeoLocation;
use App\Models\PlayerProfile;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\Auth\AccountProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** A country → region → province → city → barangay chain, as the location picker needs. */
function seedBarangayChain(): GeoLocation
{
    $rows = [
        ['id' => 'ph', 'code' => 'PH', 'name' => 'Philippines', 'parent_id' => null, 'level' => 'country'],
        ['id' => 'reg-4a', 'code' => '04', 'name' => 'CALABARZON', 'parent_id' => 'ph', 'level' => 'region'],
        ['id' => 'prov-quezon', 'code' => '0456', 'name' => 'Quezon', 'parent_id' => 'reg-4a', 'level' => 'province'],
        ['id' => 'city-mauban', 'code' => '045621', 'name' => 'Mauban', 'parent_id' => 'prov-quezon', 'level' => 'city'],
        ['id' => 'brgy-poblacion', 'code' => '045621001', 'name' => 'Poblacion', 'parent_id' => 'city-mauban', 'level' => 'barangay'],
    ];

    foreach ($rows as $row) {
        GeoLocation::create($row);
    }

    return GeoLocation::find('brgy-poblacion');
}

function registeredPlayer(string $email = 'loremz@example.test', ?string $gender = 'female'): User
{
    $user = app(AccountProvisioningService::class)->provisionPlayer([
        'name' => 'Loremz Lim',
        'email' => $email,
        'gender' => $gender,
        'password' => 'Password123',
    ]);

    $user->forceFill(['email_verified_at' => now()])->save();

    return $user->fresh();
}

function attachTenantRole(User $user, string $roleName, string $tenantSlug): void
{
    $role = Role::firstOrCreate(['name' => $roleName], ['label' => ucfirst($roleName)]);
    $tenant = Tenant::firstOrCreate(
        ['slug' => $tenantSlug],
        ['name' => ucfirst($tenantSlug), 'status' => 'active'],
    );

    TenantUser::firstOrCreate(
        ['tenant_id' => $tenant->id, 'user_id' => $user->id],
        ['role_id' => $role->id, 'status' => 'active'],
    );
}

test('registering creates the profile shell but still asks for onboarding', function (): void {
    $response = $this->postJson('/api/v1/auth/register', [
        'name' => 'Loremz Lim',
        'email' => 'loremz@example.test',
        'gender' => 'female',
        'password' => 'Password123',
        'password_confirmation' => 'Password123',
        'accept_terms' => true,
    ])->assertCreated();

    $response->assertJsonPath('data.has_player_profile', true)
        ->assertJsonPath('data.needs_gender', false)
        ->assertJsonPath('data.needs_onboarding', true);

    $profile = PlayerProfile::query()->where('user_id', $response->json('data.id'))->first();

    expect($profile)->not->toBeNull()
        ->and($profile->onboarded_at)->toBeNull()
        ->and($profile->avatar_style)->toBe('female');
});

test('onboarding is done only after the profile and the home barangay are saved', function (): void {
    $barangay = seedBarangayChain();
    $user = registeredPlayer();

    $this->actingAs($user)
        ->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.needs_onboarding', true);

    // Step 1: name, level, formats, times and visibility.
    $this->actingAs($user)
        ->patchJson('/api/v1/player/profile', [
            'display_name' => 'Loremz',
            'skill_level' => 'intermediate',
            'bio' => '',
            'play_formats' => ['doubles'],
            'preferred_times' => ['evening'],
            'visibility' => 'public',
        ])
        ->assertOk();

    // Still mid-flow: the location step is what finishes it.
    $this->actingAs($user)
        ->getJson('/api/v1/me')
        ->assertJsonPath('data.needs_onboarding', true);

    // Step 2: home barangay.
    $this->actingAs($user)
        ->patchJson('/api/v1/player/location', ['barangay_id' => $barangay->id])
        ->assertOk();

    $this->actingAs($user)
        ->getJson('/api/v1/me')
        ->assertJsonPath('data.needs_onboarding', false);

    $profile = PlayerProfile::query()->where('user_id', $user->id)->first();

    expect($profile->onboarded_at)->not->toBeNull()
        ->and($profile->skill_level)->toBe('intermediate')
        ->and($profile->barangay_id)->toBe($barangay->id);
});

test('a finished profile keeps its first onboarding time when edited later', function (): void {
    $barangay = seedBarangayChain();
    $user = registeredPlayer();
    $profile = PlayerProfile::query()->where('user_id', $user->id)->firstOrFail();
    $profile->forceFill(['onboarded_at' => now()->subWeek()])->save();
    $firstOnboardedAt = $profile->onboarded_at->toDateTimeString();

    $this->actingAs($user)
        ->patchJson('/api/v1/player/location', ['barangay_id' => $barangay->id])
        ->assertOk();

    expect($profile->refresh()->onboarded_at->toDateTimeString())->toBe($firstOnboardedAt);
});

test('non-player accounts never get onboarding, even with no profile', function (string $roleName, string $tenantSlug): void {
    $user = registeredPlayer("role-{$roleName}@example.test");

    // Drop the registration shell so only their role can keep onboarding away.
    PlayerProfile::query()->where('user_id', $user->id)->delete();
    attachTenantRole($user, $roleName, $tenantSlug);

    $this->actingAs($user)
        ->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.has_player_profile', false)
        ->assertJsonPath('data.needs_onboarding', false);
})->with([
    'venue owner' => ['owner', 'mauban-venue'],
    'venue staff' => ['staff', 'mauban-venue'],
    'organizer' => ['organizer', 'club-org'],
    'system admin' => ['admin', 'platform-admin'],
]);

test('a plain player is the only account that gets onboarding', function (): void {
    $player = registeredPlayer('plain-player@example.test');

    $this->actingAs($player)
        ->getJson('/api/v1/me')
        ->assertJsonPath('data.needs_onboarding', true);

    expect($player->isPlayerOnly())->toBeTrue();
});

test('the one-time gender choice gates the player app until /account/gender is used', function (): void {
    $user = registeredPlayer('gender-gate@example.test', null);

    $this->actingAs($user)
        ->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.needs_gender', true);

    // Only male or female counts.
    $this->actingAs($user)
        ->patchJson('/api/v1/account/gender', ['gender' => 'other'])
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => ['gender']]);

    // Choosing derives the default avatar and clears the gate.
    $this->actingAs($user)
        ->patchJson('/api/v1/account/gender', ['gender' => 'male'])
        ->assertOk()
        ->assertJsonPath('data.needs_gender', false)
        ->assertJsonPath('data.gender', 'male');

    expect(PlayerProfile::where('user_id', $user->id)->value('avatar_style'))->toBe('male');

    $this->actingAs($user)
        ->getJson('/api/v1/me')
        ->assertJsonPath('data.needs_gender', false);
});

test('a player without a gender cannot finish onboarding by picking a barangay', function (): void {
    $barangay = seedBarangayChain();
    $user = registeredPlayer('genderless-onboarding@example.test', null);

    $this->actingAs($user)
        ->patchJson('/api/v1/player/location', ['barangay_id' => $barangay->id])
        ->assertOk();

    // The barangay saves, but onboarding is never finished without the gender.
    expect(PlayerProfile::where('user_id', $user->id)->value('onboarded_at'))->toBeNull();

    $this->actingAs($user)
        ->getJson('/api/v1/me')
        ->assertJsonPath('data.needs_onboarding', true);

    $this->actingAs($user)
        ->patchJson('/api/v1/account/gender', ['gender' => 'female'])
        ->assertOk();

    // With the gender saved, the barangay step now finishes onboarding.
    $this->actingAs($user)
        ->patchJson('/api/v1/player/location', ['barangay_id' => $barangay->id])
        ->assertOk();

    expect(PlayerProfile::where('user_id', $user->id)->value('onboarded_at'))->not->toBeNull();

    $this->actingAs($user)
        ->getJson('/api/v1/me')
        ->assertJsonPath('data.needs_onboarding', false);
});
