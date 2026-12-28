<?php

use App\Models\EmailVerificationCode;
use App\Models\User;
use App\Services\Auth\GoogleAuthenticationService;
use App\Services\Auth\TotpService;
use App\Services\FileUploadService;
use Database\Seeders\PlatformAdminSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(PlatformAdminSeeder::class);
});

test('admin and sysadmin MFA login strictly validates TOTP codes', function (): void {
    $secret = 'JBSWY3DPEHPK3PXP';
    $totp = app(TotpService::class);

    $admin = createSystemAdmin('mfa-admin@courtflex.test', 'MFA Admin');
    $admin->update(['mfa_enabled' => true, 'mfa_secret' => $secret]);

    $sysadmin = createSysadmin('mfa-sysadmin@courtflex.test', 'MFA Sysadmin');
    $sysadmin->update(['mfa_enabled' => true, 'mfa_secret' => $secret]);

    foreach ([
        ['/api/v1/admin/auth/login', $admin->email, 'admin'],
        ['/api/v1/sysadmin/auth/login', $sysadmin->email, 'sysadmin'],
    ] as [$endpoint, $email, $expectedRole]) {
        // Missing MFA code is rejected
        $this->postJson($endpoint, [
            'email' => $email,
            'password' => 'Password123!',
        ])->assertUnprocessable();

        // Arbitrary/wrong MFA code is rejected
        $this->postJson($endpoint, [
            'email' => $email,
            'password' => 'Password123!',
            'mfa_code' => '000000',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['mfa_code']);

        // Valid TOTP code succeeds
        $validCode = $totp->generate($secret);

        $this->postJson($endpoint, [
            'email' => $email,
            'password' => 'Password123!',
            'mfa_code' => $validCode,
        ])->assertOk()
            ->assertJsonPath('data.user.active_role', $expectedRole);
    }
});

test('sysadmin forgot-password and reset-password flow works end to end', function (): void {
    $sysadmin = createSysadmin('reset-sysadmin@courtflex.test', 'Reset Sysadmin');

    $this->postJson('/api/v1/sysadmin/auth/forgot-password', [
        'email' => $sysadmin->email,
    ])->assertOk()
        ->assertJsonPath('data.reset_token_sent', true);

    $this->assertDatabaseHas('password_reset_tokens', [
        'email' => $sysadmin->email,
    ]);

    // Replace stored hash with a known token to exercise resetPassword()
    $plainToken = 'known-reset-token-1234567890';
    DB::table('password_reset_tokens')
        ->where('email', $sysadmin->email)
        ->update(['token' => Hash::make($plainToken), 'created_at' => now()]);

    // Invalid token is rejected
    $this->postJson('/api/v1/sysadmin/auth/reset-password', [
        'email' => $sysadmin->email,
        'token' => 'wrong-token',
        'password' => 'NewSecurePass123!',
        'password_confirmation' => 'NewSecurePass123!',
    ])->assertUnprocessable();

    // Valid token updates password
    $this->postJson('/api/v1/sysadmin/auth/reset-password', [
        'email' => $sysadmin->email,
        'token' => $plainToken,
        'password' => 'NewSecurePass123!',
        'password_confirmation' => 'NewSecurePass123!',
    ])->assertOk();

    expect(Hash::check('NewSecurePass123!', $sysadmin->fresh()->password))->toBeTrue();
});

test('player verify-email requires authentication and a valid 6-digit verification code', function (): void {
    // Unauthenticated call is rejected
    $this->postJson('/api/v1/players/auth/verify-email', ['code' => '123456'])
        ->assertUnauthorized();

    $player = User::create([
        'name' => 'Verify Player',
        'email' => 'verify-player@courtflex.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
        'email_verified_at' => null,
    ]);

    // Request verification code
    $this->actingAs($player)
        ->postJson('/api/v1/players/auth/email/verification-notification')
        ->assertOk();

    $record = EmailVerificationCode::where('user_id', $player->id)->first();
    expect($record)->not->toBeNull();

    // Seed a known 6-digit code
    $record->update(['code_hash' => Hash::make('654321'), 'attempts' => 0, 'expires_at' => now()->addMinutes(10)]);

    // Wrong code is rejected
    $this->actingAs($player)
        ->postJson('/api/v1/players/auth/verify-email', ['code' => '111111'])
        ->assertUnprocessable();

    expect($player->fresh()->email_verified_at)->toBeNull();

    // Correct code verifies email
    $this->actingAs($player)
        ->postJson('/api/v1/players/auth/verify-email', ['code' => '654321'])
        ->assertOk();

    expect($player->fresh()->email_verified_at)->not->toBeNull();
});

test('an expired email code is refused even when it is typed correctly', function (): void {
    $player = User::create([
        'name' => 'Late Player',
        'email' => 'late-player@courtflex.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
        'email_verified_at' => null,
    ]);
    $this->actingAs($player)->postJson('/api/v1/players/auth/email/verification-notification')->assertOk();
    EmailVerificationCode::where('user_id', $player->id)->first()
        ->update(['code_hash' => Hash::make('654321'), 'attempts' => 0, 'expires_at' => now()->subMinute()]);

    $this->actingAs($player)->postJson('/api/v1/players/auth/verify-email', ['code' => '654321'])->assertUnprocessable();

    expect($player->fresh()->email_verified_at)->toBeNull();
});

test('a password reset link stops working once it is too old or has been used', function (): void {
    $player = User::create([
        'name' => 'Reset Player',
        'email' => 'reset-player@courtflex.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
        'email_verified_at' => now(),
    ]);
    $reset = fn (string $token) => $this->postJson('/api/v1/auth/reset-password', [
        'token' => $token, 'password' => 'NewPassword456!', 'password_confirmation' => 'NewPassword456!',
    ]);
    $issue = fn (DateTimeInterface $at) => DB::table('password_reset_tokens')
        ->updateOrInsert(['email' => $player->email], ['token' => Hash::make('reset-token'), 'created_at' => $at]);

    $issue(now()->subMinutes(31));
    $reset('reset-token')->assertStatus(410);
    expect(Hash::check('Password123!', $player->fresh()->password))->toBeTrue();

    $issue(now());
    $reset('reset-token')->assertOk();
    $reset('reset-token')->assertStatus(410);
    expect(Hash::check('NewPassword456!', $player->fresh()->password))->toBeTrue();
});

test('Google ID token verification validates RS256 cryptographic signatures against Google certs', function (): void {
    if (! function_exists('openssl_pkey_new')) {
        $this->markTestSkipped('OpenSSL extension not available.');
    }

    // Generate an ephemeral RSA keypair and export its PEM public key
    $privateKey = openssl_pkey_new([
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);

    if ($privateKey === false) {
        $this->markTestSkipped('OpenSSL RSA key generation requires openssl.cnf on this host.');
    }

    $details = openssl_pkey_get_details($privateKey);
    $pemCert = $details['key'];

    Cache::forget('google_oauth_x509_certs');
    Http::fake([
        'https://www.googleapis.com/oauth2/v1/certs' => Http::response(['test-kid-1' => $pemCert], 200),
    ]);
    config(['services.google.client_id' => 'test-client-id.apps.googleusercontent.com']);

    $base64Url = static fn (string $data): string => rtrim(strtr(base64_encode($data), '+/', '-_'), '=');

    $header = $base64Url(json_encode(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => 'test-kid-1'], JSON_THROW_ON_ERROR));
    $payload = $base64Url(json_encode([
        'iss' => 'https://accounts.google.com',
        'aud' => 'test-client-id.apps.googleusercontent.com',
        'sub' => 'google-sub-999',
        'email' => 'verified.google@courtflex.test',
        'email_verified' => true,
        'name' => 'Verified Google User',
        'exp' => time() + 3600,
    ], JSON_THROW_ON_ERROR));

    openssl_sign($header.'.'.$payload, $rawSig, $privateKey, OPENSSL_ALGO_SHA256);
    $validJwt = $header.'.'.$payload.'.'.$base64Url($rawSig);

    $service = app(GoogleAuthenticationService::class);
    $claims = $service->verifyIdToken($validJwt);

    expect($claims['id'])->toBe('google-sub-999')
        ->and($claims['email'])->toBe('verified.google@courtflex.test')
        ->and($claims['email_verified'])->toBeTrue();

    // Tampered signature must be rejected
    $tamperedJwt = $header.'.'.$payload.'.'.$base64Url('tampered-signature');
    expect(fn () => $service->verifyIdToken($tamperedJwt))
        ->toThrow(InvalidArgumentException::class);
});

test('FileUploadService resolves upload disk from config without env()', function (): void {
    config(['filesystems.upload_disk' => 's3']);

    expect(app(FileUploadService::class)->getDisk())->toBe('s3');
});
