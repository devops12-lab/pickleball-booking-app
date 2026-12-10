<?php

use App\Models\GeoLocation;
use App\Models\TenantUser;
use App\Models\User;
use App\Models\VenueProfile;
use App\Services\Auth\AccountProvisioningService;
use App\Services\Auth\GoogleAuthenticationService;
use App\Services\Mail\EmailSettingsService;
use Database\Seeders\PlatformAdminSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;

uses(RefreshDatabase::class);

const OWNER_GOOGLE_FRONTEND = 'http://127.0.0.1:5174';

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(PlatformAdminSeeder::class);
    config([
        'services.google.enabled' => true,
        'app.frontend_url' => OWNER_GOOGLE_FRONTEND,
    ]);
});

afterEach(function (): void {
    GoogleAuthenticationService::stopFaking();
});

/**
 * The geo chain a venue sign-up validates against.
 */
function seedOwnerSignupGeo(): GeoLocation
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

    return GeoLocation::findOrFail('brgy-poblacion');
}

/**
 * @return array<string, mixed>
 */
function ownerVenuePayload(GeoLocation $barangay, string $name = 'Sunset Pickle Club'): array
{
    return [
        'venue' => [
            'name' => $name,
            'latitude' => 14.1234,
            'longitude' => 121.5678,
            'barangay_id' => $barangay->id,
            'address' => '12 Mabini Street',
            'court_count' => 1,
            'contact_phone' => '09171234567',
            'contact_email' => 'venue@sunsetpickle.test',
        ],
        'courts' => [
            'indoor_outdoor' => 'outdoor',
            'opens_at' => '06:00',
            'closes_at' => '22:00',
            'hourly_rate' => 300,
        ],
    ];
}

/**
 * Sign in through the browser Google flow and return the callback response.
 */
function googleOwnerCallback(object $test, string $email, string $googleId): TestResponse
{
    $fake = (new SocialiteUser)->map([
        'id' => $googleId,
        'name' => 'Owner Google',
        'email' => $email,
        'avatar' => 'https://example.com/owner.jpg',
    ]);
    $fake->user = ['email_verified' => true];

    Socialite::fake('google', $fake);

    $state = base64_encode((string) json_encode(['role' => 'owner', 'intent' => 'register']));

    return $test->withHeader('Referer', 'https://accounts.google.com/')
        ->get('/api/v1/auth/google/callback?state='.urlencode($state));
}

/**
 * Request and verify a 6-digit code for an authenticated Google owner.
 * Captures the code from the EmailSettingsService spy.
 */
function verifyGoogleOwnerEmail(object $test): void
{
    $spy = Mockery::spy(EmailSettingsService::class);
    app()->instance(EmailSettingsService::class, $spy);

    $codeResponse = $test->withHeader('Referer', OWNER_GOOGLE_FRONTEND)
        ->postJson('/api/v1/owner-signup/google/code')
        ->assertCreated();

    $verificationId = $codeResponse->json('data.verification_id');

    // Extract the plaintext code from the spy's captured email body.
    $capturedCode = null;
    $spy->shouldHaveReceived('trySend')->once()->withArgs(function ($email, $subject, $body) use (&$capturedCode): bool {
        if (is_array($body) && preg_match('/\b(\d{6})\b/', $body[0] ?? '', $matches)) {
            $capturedCode = $matches[1];
        }

        return true;
    });

    expect($capturedCode)->not->toBeNull();

    $test->withHeader('Referer', OWNER_GOOGLE_FRONTEND)
        ->postJson('/api/v1/owner-signup/google/verify', [
            'verification_id' => $verificationId,
            'code' => $capturedCode,
        ])
        ->assertOk()
        ->assertJsonPath('data.verified', true);
}

test('a new Google venue-owner signup is not a player and waits on the email verification step', function (): void {
    googleOwnerCallback($this, 'new.owner@courtflex.test', 'google-owner-new-1')
        ->assertRedirect(OWNER_GOOGLE_FRONTEND.'/join/owner?google=1');

    $user = User::query()->where('email', 'new.owner@courtflex.test')->firstOrFail();

    expect($user->signup_intent)->toBe(User::SIGNUP_INTENT_OWNER)
        ->and($user->email_verified_at)->toBeNull()
        ->and($user->isPlayerOnly())->toBeFalse()
        ->and($user->getAvailableRoles())->toBe([]);

    // No player profile or tenant membership was invented for them.
    $this->assertDatabaseMissing('player_profiles', ['user_id' => $user->id]);
    $this->assertDatabaseMissing('tenant_users', ['user_id' => $user->id]);

    $this->withHeader('Referer', OWNER_GOOGLE_FRONTEND)
        ->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.pending_owner', true)
        ->assertJsonPath('data.email_verified', false)
        ->assertJsonPath('data.needs_onboarding', false)
        ->assertJsonPath('data.is_organizer', false)
        ->assertJsonPath('data.global_roles', [])
        ->assertJsonPath('data.memberships', []);
});

test('Google owner cannot create venue without email verification', function (): void {
    $barangay = seedOwnerSignupGeo();

    googleOwnerCallback($this, 'unverified.owner@courtflex.test', 'google-owner-unverified-1')
        ->assertRedirect(OWNER_GOOGLE_FRONTEND.'/join/owner?google=1');

    $this->withHeader('Referer', OWNER_GOOGLE_FRONTEND)
        ->postJson('/api/v1/owner-signup', ownerVenuePayload($barangay))
        ->assertUnprocessable()
        ->assertJsonFragment(['Verify your email before creating a venue.']);
});

test('Google owner can request and verify a 6-digit email code', function (): void {
    googleOwnerCallback($this, 'code.owner@courtflex.test', 'google-owner-code-1')
        ->assertRedirect(OWNER_GOOGLE_FRONTEND.'/join/owner?google=1');

    verifyGoogleOwnerEmail($this);

    $user = User::query()->where('email', 'code.owner@courtflex.test')->firstOrFail();
    expect($user->email_verified_at)->not->toBeNull();

    $this->withHeader('Referer', OWNER_GOOGLE_FRONTEND)
        ->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.email_verified', true)
        ->assertJsonPath('data.pending_owner', true);
});

test('submitting the venue after email verification turns the pending Google owner into a real owner', function (): void {
    $barangay = seedOwnerSignupGeo();

    googleOwnerCallback($this, 'finish.owner@courtflex.test', 'google-owner-finish-1')
        ->assertRedirect(OWNER_GOOGLE_FRONTEND.'/join/owner?google=1');

    $user = User::query()->where('email', 'finish.owner@courtflex.test')->firstOrFail();

    // Verify email first via 6-digit code.
    verifyGoogleOwnerEmail($this);

    // Now submit the venue.
    $this->withHeader('Referer', OWNER_GOOGLE_FRONTEND)
        ->postJson('/api/v1/owner-signup', ownerVenuePayload($barangay))
        ->assertCreated()
        ->assertJsonPath('data.status', 'active');

    expect($user->refresh()->signup_intent)->toBeNull();

    $membership = TenantUser::query()
        ->where('user_id', $user->id)
        ->with('role')
        ->firstOrFail();

    expect($membership->status)->toBe('active')
        ->and($membership->role->name)->toBe('owner');

    // Venue is immediately active — no admin approval needed.
    $venueProfile = VenueProfile::query()
        ->whereHas('tenant.tenantUsers', fn ($q) => $q->where('user_id', $user->id))
        ->firstOrFail();

    expect($venueProfile->status)->toBe('active');

    $this->withHeader('Referer', OWNER_GOOGLE_FRONTEND)
        ->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.pending_owner', false)
        ->assertJsonPath('data.needs_onboarding', false)
        ->assertJsonPath('data.memberships.0.role_key', 'owner');
});

test('an existing Google player signing in from the owner page is sent to the venue step and becomes an owner', function (): void {
    $barangay = seedOwnerSignupGeo();

    // An existing player who registered with Google, not a password account.
    $player = app(AccountProvisioningService::class)->provisionPlayer([
        'name' => 'Existing Player',
        'email' => 'player.owner@courtflex.test',
    ], [
        'id' => 'google-player-owner-1',
        'email' => 'player.owner@courtflex.test',
        'avatar' => null,
    ]);

    $fake = (new SocialiteUser)->map([
        'id' => 'google-player-owner-1',
        'name' => 'Existing Player',
        'email' => 'player.owner@courtflex.test',
    ]);
    $fake->user = ['email_verified' => true];
    Socialite::fake('google', $fake);

    // login intent: an existing account is signed in, then routed to add a venue.
    $state = base64_encode((string) json_encode(['role' => 'owner', 'intent' => 'login']));

    $this->withHeader('Referer', 'https://accounts.google.com/')
        ->get('/api/v1/auth/google/callback?state='.urlencode($state))
        ->assertRedirect(OWNER_GOOGLE_FRONTEND.'/join/owner?google=1');

    expect(User::query()->where('email', 'player.owner@courtflex.test')->count())->toBe(1);

    // The player is not a pending owner: they keep their player account.
    expect($player->refresh()->signup_intent)->toBeNull();

    $this->withHeader('Referer', OWNER_GOOGLE_FRONTEND)
        ->postJson('/api/v1/owner-signup', ownerVenuePayload($barangay, 'Riverside Pickle Hub'))
        ->assertCreated();

    $membership = TenantUser::query()
        ->where('user_id', $player->id)
        ->with('role')
        ->firstOrFail();

    expect($membership->role->name)->toBe('owner');

    // Their player profile survived: they can still play and now also run a venue.
    $this->assertDatabaseHas('player_profiles', ['user_id' => $player->id]);

    $this->withHeader('Referer', OWNER_GOOGLE_FRONTEND)
        ->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.pending_owner', false)
        ->assertJsonPath('data.memberships.0.role_key', 'owner');
});

test('organizer Google signup stays a pending organizer and is never a pending owner', function (): void {
    $fake = (new SocialiteUser)->map([
        'id' => 'google-organizer-1',
        'name' => 'Organizer Person',
        'email' => 'organizer.new@courtflex.test',
    ]);
    $fake->user = ['email_verified' => true];
    Socialite::fake('google', $fake);

    $state = base64_encode((string) json_encode(['role' => 'organizer', 'intent' => 'register']));

    $this->withHeader('Referer', 'https://accounts.google.com/')
        ->get('/api/v1/auth/google/callback?state='.urlencode($state))
        ->assertRedirect(OWNER_GOOGLE_FRONTEND.'/join/organizer?google_status=pending');

    $user = User::query()->where('email', 'organizer.new@courtflex.test')->firstOrFail();

    expect($user->signup_intent)->toBeNull()
        ->and($user->organizer_status)->toBe('pending');
});

test('resending the Google owner verification code too quickly is rate-limited', function (): void {
    googleOwnerCallback($this, 'rate.owner@courtflex.test', 'google-owner-rate-1')
        ->assertRedirect(OWNER_GOOGLE_FRONTEND.'/join/owner?google=1');

    $this->withHeader('Referer', OWNER_GOOGLE_FRONTEND)
        ->postJson('/api/v1/owner-signup/google/code')
        ->assertCreated();

    $this->withHeader('Referer', OWNER_GOOGLE_FRONTEND)
        ->postJson('/api/v1/owner-signup/google/code')
        ->assertStatus(429);
});
