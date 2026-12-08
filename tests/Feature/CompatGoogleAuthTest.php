<?php

use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Models\UserAuthProvider;
use App\Services\Auth\GoogleAuthenticationService;
use Database\Seeders\PlatformAdminSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(PlatformAdminSeeder::class);
    config(['services.google.enabled' => true]);
});

afterEach(function (): void {
    GoogleAuthenticationService::stopFaking();
});

test('POST /api/v1/auth/google with intent=login rejects unregistered Google account and does not create a user', function (): void {
    GoogleAuthenticationService::fake([
        'sub' => 'google-unregistered-1',
        'email' => 'unregistered.player@courtflex.test',
        'name' => 'Unregistered Player',
    ]);

    $this->postJson('/api/v1/auth/google', [
        'credential' => 'mock-google-id-token',
        'intent' => 'login',
    ])->assertNotFound()
        ->assertJsonPath('message', 'This Google account is not yet registered. Please register first.')
        ->assertJsonPath('errors.code.0', 'google_not_registered');

    $this->assertDatabaseMissing('users', ['email' => 'unregistered.player@courtflex.test']);
});

test('POST /api/v1/auth/google with intent=register provisions a new player and rejects an already-registered email', function (): void {
    GoogleAuthenticationService::fake([
        'sub' => 'google-spa-player-1',
        'email' => 'new.google.player@courtflex.test',
        'name' => 'Google Player',
        'picture' => 'https://example.com/avatar.jpg',
    ]);

    $response = $this->postJson('/api/v1/auth/google', [
        'credential' => 'mock-google-id-token',
        'intent' => 'register',
        'role' => 'player',
    ]);

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.email', 'new.google.player@courtflex.test')
        ->assertJsonPath('data.email_verified', true);

    $this->assertDatabaseHas('users', ['email' => 'new.google.player@courtflex.test']);
    $this->assertDatabaseHas('user_auth_providers', [
        'provider' => 'google',
        'provider_user_id' => 'google-spa-player-1',
    ]);

    // Attempting to register again with the same email must fail with 409
    $this->postJson('/api/v1/auth/google', [
        'credential' => 'mock-google-id-token',
        'intent' => 'register',
        'role' => 'player',
    ])->assertConflict()
        ->assertJsonPath('message', 'This email is already registered. Please sign in instead.')
        ->assertJsonPath('errors.code.0', 'google_already_exists');
});

test('POST /api/v1/auth/google with intent=login signs in a Google-registered owner and blocks a password-registered owner', function (): void {
    $tenant = Tenant::create([
        'name' => 'Sunny Courts',
        'slug' => 'sunny-courts',
        'business_email' => 'sunny@courtflex.test',
        'status' => 'active',
    ]);
    $ownerRole = Role::where('name', 'owner')->firstOrFail();

    // 1. Password-registered owner MUST be rejected from Google sign-in (no auto-linking)
    $passwordOwner = User::create([
        'name' => 'Password Owner',
        'email' => 'password.owner@courtflex.test',
        'password' => Hash::make('Password123!'),
        'auth_provider' => User::AUTH_PROVIDER_PASSWORD,
        'account_status' => 'active',
    ]);
    TenantUser::create([
        'tenant_id' => $tenant->id,
        'user_id' => $passwordOwner->id,
        'role_id' => $ownerRole->id,
        'status' => 'active',
    ]);

    GoogleAuthenticationService::fake([
        'sub' => 'google-spa-password-owner',
        'email' => 'password.owner@courtflex.test',
        'name' => 'Password Owner',
    ]);

    $this->postJson('/api/v1/auth/google', [
        'id_token' => 'mock-google-id-token',
        'intent' => 'login',
    ])->assertForbidden()
        ->assertJsonPath('errors.code.0', 'google_provider_mismatch');

    $this->assertDatabaseMissing('user_auth_providers', [
        'user_id' => $passwordOwner->id,
        'provider' => 'google',
    ]);

    // 2. Google-registered owner signs in cleanly with Google and exposes auth_provider=google
    $googleOwner = User::create([
        'name' => 'Owner Sam',
        'email' => 'owner.google@courtflex.test',
        'password' => Hash::make('Password123!'),
        'auth_provider' => User::AUTH_PROVIDER_GOOGLE,
        'google_id' => 'google-spa-owner-1',
        'account_status' => 'active',
    ]);
    UserAuthProvider::create([
        'user_id' => $googleOwner->id,
        'provider' => 'google',
        'provider_user_id' => 'google-spa-owner-1',
        'provider_email' => 'owner.google@courtflex.test',
    ]);
    TenantUser::create([
        'tenant_id' => $tenant->id,
        'user_id' => $googleOwner->id,
        'role_id' => $ownerRole->id,
        'status' => 'active',
    ]);

    GoogleAuthenticationService::fake([
        'sub' => 'google-spa-owner-1',
        'email' => 'owner.google@courtflex.test',
        'name' => 'Owner Sam',
    ]);

    $this->postJson('/api/v1/auth/google', [
        'id_token' => 'mock-google-id-token',
        'intent' => 'login',
    ])->assertOk()
        ->assertJsonPath('data.email', 'owner.google@courtflex.test')
        ->assertJsonPath('data.auth_provider', 'google')
        ->assertJsonPath('data.memberships.0.role_key', 'owner');
});

test('POST /api/v1/auth/google strictly blocks admin and sysadmin accounts', function (): void {
    $admin = createSystemAdmin('google-admin@courtflex.test', 'Admin User');
    $sysadmin = createSysadmin('google-sysadmin@courtflex.test', 'Sysadmin User');

    foreach ([$admin, $sysadmin] as $account) {
        GoogleAuthenticationService::fake([
            'sub' => 'google-sub-'.$account->id,
            'email' => $account->email,
            'name' => $account->name,
        ]);

        $this->postJson('/api/v1/auth/google', [
            'id_token' => 'mock-google-id-token',
            'intent' => 'login',
        ])->assertForbidden()
            ->assertJsonPath('errors.code.0', 'google_admin_blocked');
    }
});

test('POST /api/v1/auth/google blocks suspended accounts and pending organizers', function (): void {
    User::create([
        'name' => 'Suspended User',
        'email' => 'suspended.google@courtflex.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'suspended',
    ]);

    GoogleAuthenticationService::fake([
        'sub' => 'google-suspended-1',
        'email' => 'suspended.google@courtflex.test',
        'name' => 'Suspended User',
    ]);

    $this->postJson('/api/v1/auth/google', ['id_token' => 'mock', 'intent' => 'login'])
        ->assertForbidden()
        ->assertJsonPath('errors.code.0', 'google_suspended');

    User::create([
        'name' => 'Pending Organizer',
        'email' => 'pending.org@courtflex.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
        'organizer_status' => 'pending',
    ]);

    GoogleAuthenticationService::fake([
        'sub' => 'google-pending-org-1',
        'email' => 'pending.org@courtflex.test',
        'name' => 'Pending Organizer',
    ]);

    $this->postJson('/api/v1/auth/google', ['id_token' => 'mock', 'intent' => 'login'])
        ->assertForbidden()
        ->assertJsonPath('errors.code.0', 'google_pending_approval');
});

test('GET /api/v1/auth/google/redirect returns Socialite OAuth redirect URL', function (): void {
    Socialite::fake('google');

    $this->getJson('/api/v1/auth/google/redirect?role=player&intent=login')
        ->assertOk()
        ->assertJsonStructure(['data' => ['redirect_url']]);
});

test('GET /api/v1/auth/google/callback redirects with specific errors on login-not-registered and register-already-exists', function (): void {
    config(['app.frontend_url' => 'http://127.0.0.1:5174']);

    // 1. Login with unregistered Google user -> /login?error=google_not_registered
    $unregistered = (new SocialiteUser)->map([
        'id' => 'socialite-unregistered-1',
        'name' => 'New Person',
        'email' => 'brandnew@courtflex.test',
    ]);
    $unregistered->user = ['email_verified' => true];
    Socialite::fake('google', $unregistered);

    $loginState = base64_encode((string) json_encode(['role' => 'player', 'intent' => 'login']));
    $this->get('/api/v1/auth/google/callback?state='.urlencode($loginState))
        ->assertRedirect('http://127.0.0.1:5174/login?error=google_not_registered');

    $this->assertDatabaseMissing('users', ['email' => 'brandnew@courtflex.test']);

    // 2. Register with already-existing email -> redirects to originating register page with google_already_exists
    User::create([
        'name' => 'Existing User',
        'email' => 'existing@courtflex.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
    ]);

    $existing = (new SocialiteUser)->map([
        'id' => 'socialite-existing-1',
        'name' => 'Existing User',
        'email' => 'existing@courtflex.test',
    ]);
    $existing->user = ['email_verified' => true];
    Socialite::fake('google', $existing);

    foreach ([
        'player' => '/register',
        'owner' => '/join/owner',
        'organizer' => '/join/organizer',
    ] as $role => $path) {
        $regState = base64_encode((string) json_encode(['role' => $role, 'intent' => 'register']));
        $this->get('/api/v1/auth/google/callback?state='.urlencode($regState))
            ->assertRedirect("http://127.0.0.1:5174{$path}?error=google_already_exists");
    }
});

test('browser OAuth callback registers new user with intent=register and persists session cookie for GET /api/v1/me', function (): void {
    $fakeUser = (new SocialiteUser)->map([
        'id' => 'socialite-browser-456',
        'name' => 'Browser Google Player',
        'email' => 'browser.google@courtflex.test',
        'avatar' => 'https://example.com/browser.jpg',
    ]);
    $fakeUser->user = ['email_verified' => true];

    Socialite::fake('google', $fakeUser);

    $registerState = base64_encode((string) json_encode(['role' => 'player', 'intent' => 'register']));

    // Simulate browser returning from Google (Referer is accounts.google.com, NOT the SPA origin)
    $callbackResponse = $this->withHeader('Referer', 'https://accounts.google.com/')
        ->get('/api/v1/auth/google/callback?state='.urlencode($registerState));

    $callbackResponse->assertRedirect();

    // Subsequent SPA call to /api/v1/me must be authenticated via the persisted session cookie
    $this->withHeader('Referer', 'http://localhost:5174')
        ->getJson('/api/v1/me')
        ->assertOk()
        ->assertJsonPath('data.email', 'browser.google@courtflex.test');
});

test('public app-config exposes google_auth_enabled and google_client_id without leaking client_secret', function (): void {
    config([
        'services.google.enabled' => true,
        'services.google.client_id' => 'demo-client-id.apps.googleusercontent.com',
        'services.google.client_secret' => 'super-secret-do-not-leak',
    ]);

    $response = $this->getJson('/api/v1/public/app-config');

    $response->assertOk()
        ->assertJsonPath('data.google_auth_enabled', true)
        ->assertJsonPath('data.google_client_id', 'demo-client-id.apps.googleusercontent.com');

    expect($response->getContent())->not->toContain('super-secret-do-not-leak');

    config(['services.google.enabled' => false]);

    $this->getJson('/api/v1/public/app-config')
        ->assertOk()
        ->assertJsonPath('data.google_auth_enabled', false)
        ->assertJsonPath('data.google_client_id', null);
});

test('Google-registered users are strictly blocked from password login, password change, and password reset', function (): void {
    GoogleAuthenticationService::fake([
        'sub' => 'google-strict-user-1',
        'email' => 'strict.google@courtflex.test',
        'name' => 'Strict Google Player',
    ]);

    $this->postJson('/api/v1/auth/google', [
        'credential' => 'mock-google-id-token',
        'intent' => 'register',
        'role' => 'player',
    ])->assertOk()
        ->assertJsonPath('data.auth_provider', 'google');

    $user = User::where('email', 'strict.google@courtflex.test')->firstOrFail();
    expect($user->auth_provider)->toBe(User::AUTH_PROVIDER_GOOGLE);

    // 1. Blocked from changing password
    $this->actingAs($user)
        ->postJson('/api/v1/account/password', [
            'current_password' => 'anything',
            'password' => 'NewPassword123!',
            'password_confirmation' => 'NewPassword123!',
        ])
        ->assertForbidden();

    // 2. Forgot password does NOT generate a reset token for Google accounts
    $this->postJson('/api/v1/auth/forgot-password', [
        'email' => 'strict.google@courtflex.test',
    ])->assertOk();
    $this->assertDatabaseMissing('password_reset_tokens', [
        'email' => 'strict.google@courtflex.test',
    ]);

    // 3. Blocked from email/password login (compat + role endpoint)
    $this->postJson('/api/v1/auth/login', [
        'email' => 'strict.google@courtflex.test',
        'password' => 'Password123!',
    ])->assertUnprocessable()
        ->assertJsonPath('errors.code.0', 'auth_provider_google_only');

    $this->postJson('/api/v1/players/auth/login', [
        'email' => 'strict.google@courtflex.test',
        'password' => 'Password123!',
    ])->assertForbidden();
});

test('owner, staff, organizer, and admin can upload and remove their profile avatar via /api/v1/account/avatar', function (): void {
    Storage::fake(config('filesystems.upload_disk', 'public'));

    $tenant = Tenant::create([
        'name' => 'Avatar Venue',
        'slug' => 'avatar-venue',
        'business_email' => 'avatar@courtflex.test',
        'status' => 'active',
    ]);

    $owner = User::factory()->create(['account_status' => 'active', 'auth_provider' => 'password']);
    TenantUser::create([
        'tenant_id' => $tenant->id,
        'user_id' => $owner->id,
        'role_id' => Role::where('name', 'owner')->firstOrFail()->id,
        'status' => 'active',
    ]);

    $staff = User::factory()->create(['account_status' => 'active', 'auth_provider' => 'password']);
    TenantUser::create([
        'tenant_id' => $tenant->id,
        'user_id' => $staff->id,
        'role_id' => Role::where('name', 'staff')->firstOrFail()->id,
        'staff_role' => 'frontdesk',
        'status' => 'active',
    ]);

    $organizer = User::factory()->create([
        'account_status' => 'active',
        'organizer_status' => 'approved',
        'auth_provider' => 'google',
    ]);

    $admin = createSystemAdmin('avatar.admin@courtflex.test', 'Avatar Admin');

    foreach ([$owner, $staff, $organizer, $admin] as $actor) {
        $file = UploadedFile::fake()->image('avatar.png', 200, 200);

        $upload = $this->actingAs($actor)
            ->post('/api/v1/account/avatar', ['avatar' => $file], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.auth_provider', $actor->auth_provider);

        expect($upload->json('data.avatar_url'))->not->toBeNull();

        $this->actingAs($actor)
            ->deleteJson('/api/v1/account/avatar')
            ->assertOk()
            ->assertJsonPath('data.avatar_url', null);
    }
});
