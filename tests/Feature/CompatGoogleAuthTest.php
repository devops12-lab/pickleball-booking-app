<?php

use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Services\Auth\GoogleAuthenticationService;
use Database\Seeders\PlatformAdminSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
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

test('POST /api/v1/auth/google with intent=login signs in an existing owner and links Google provider', function (): void {
    $tenant = Tenant::create([
        'name' => 'Sunny Courts',
        'slug' => 'sunny-courts',
        'business_email' => 'sunny@courtflex.test',
        'status' => 'active',
    ]);
    $ownerRole = Role::where('name', 'owner')->firstOrFail();

    $owner = User::create([
        'name' => 'Owner Sam',
        'email' => 'owner.google@courtflex.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
    ]);
    TenantUser::create([
        'tenant_id' => $tenant->id,
        'user_id' => $owner->id,
        'role_id' => $ownerRole->id,
        'status' => 'active',
    ]);

    GoogleAuthenticationService::fake([
        'sub' => 'google-spa-owner-1',
        'email' => 'owner.google@courtflex.test',
        'name' => 'Owner Sam',
    ]);

    $response = $this->postJson('/api/v1/auth/google', [
        'id_token' => 'mock-google-id-token',
        'intent' => 'login',
    ]);

    $response->assertOk()
        ->assertJsonPath('data.email', 'owner.google@courtflex.test')
        ->assertJsonPath('data.memberships.0.role_key', 'owner');

    $this->assertDatabaseHas('user_auth_providers', [
        'user_id' => $owner->id,
        'provider' => 'google',
        'provider_user_id' => 'google-spa-owner-1',
    ]);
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
