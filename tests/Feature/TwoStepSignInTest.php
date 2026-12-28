<?php

use App\Models\User;
use App\Services\Auth\MfaService;
use App\Services\Auth\TotpService;
use Database\Seeders\PlatformAdminSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(PlatformAdminSeeder::class);
});

/** An account with two-step sign-in on, and its key. */
function withTwoStep(User $user): string
{
    $secret = app(MfaService::class)->begin($user)['secret'];
    $user->forceFill(['mfa_enabled' => true])->save();

    return $secret;
}

function codeFor(string $secret): string
{
    return app(TotpService::class)->generate($secret);
}

test('the app sign-in page asks an admin with two-step sign-in for a code', function (): void {
    $admin = createSystemAdmin('two-step@courtflex.test');
    $secret = withTwoStep($admin);
    $credentials = ['email' => $admin->email, 'password' => 'Password123!'];

    $this->postJson('/api/v1/auth/login', $credentials)
        ->assertUnprocessable()->assertJsonValidationErrors(['mfa_code']);
    $this->assertGuest('web');

    $this->postJson('/api/v1/auth/login', [...$credentials, 'mfa_code' => '000000'])
        ->assertUnprocessable()->assertJsonValidationErrors(['mfa_code']);
    $this->assertGuest('web');

    $this->postJson('/api/v1/auth/login', [...$credentials, 'mfa_code' => codeFor($secret)])
        ->assertOk()->assertJsonPath('data.two_step_enabled', true);
    $this->assertAuthenticatedAs($admin->fresh(), 'web');
});

test('a wrong password never reveals that two-step sign-in is on', function (): void {
    $admin = createSystemAdmin('two-step@courtflex.test');
    withTwoStep($admin);

    $this->postJson('/api/v1/auth/login', ['email' => $admin->email, 'password' => 'not-it'])
        ->assertUnprocessable()->assertJsonMissingValidationErrors(['mfa_code']);
});

test('the system admin panel asks for the code', function (): void {
    $sysadmin = createSysadmin('two-step-sys@courtflex.test');
    $secret = withTwoStep($sysadmin);
    $credentials = ['email' => $sysadmin->email, 'password' => 'Password123!'];

    $this->post('/sysadmin/login', $credentials)->assertSessionHasErrors('mfa_code');
    $this->assertGuest('sysadmin');

    $this->post('/sysadmin/login', [...$credentials, 'mfa_code' => codeFor($secret)])
        ->assertRedirect(route('sysadmin.panel'));
    $this->assertAuthenticatedAs($sysadmin->fresh(), 'sysadmin');
});

test('a code works once', function (): void {
    $admin = createSystemAdmin('two-step@courtflex.test');
    $code = codeFor(withTwoStep($admin));
    $mfa = app(MfaService::class);

    expect($mfa->refusal($admin, $code))->toBeNull()
        ->and($mfa->refusal($admin, $code))->toContain('already used');
});

test('five wrong codes lock the second step, even for the right code', function (): void {
    $admin = createSystemAdmin('two-step@courtflex.test');
    $secret = withTwoStep($admin);
    $mfa = app(MfaService::class);

    foreach (range(1, 5) as $try) {
        $mfa->refusal($admin, 'abcdef');
    }

    expect($mfa->refusal($admin, codeFor($secret)))->toContain('Too many wrong codes');

    $this->travel(16)->minutes();
    expect($mfa->refusal($admin, app(TotpService::class)->generate($secret)))->toBeNull();
});

test('an admin turns two-step sign-in on and off from the app', function (): void {
    $admin = createSystemAdmin('two-step@courtflex.test');

    $this->actingAs($admin)->postJson('/api/v1/account/two-step/setup', ['current_password' => 'wrong'])
        ->assertUnprocessable()->assertJsonValidationErrors(['current_password']);

    $secret = $this->postJson('/api/v1/account/two-step/setup', ['current_password' => 'Password123!'])
        ->assertOk()->json('data.secret');

    // The key is stored encrypted, and does nothing before it is confirmed.
    expect(DB::table('users')->where('id', $admin->id)->value('mfa_secret'))->not->toContain($secret)
        ->and(strlen((string) DB::table('users')->where('id', $admin->id)->value('mfa_secret')))->toBeLessThanOrEqual(255)
        ->and($admin->fresh()->mfa_enabled)->toBeFalse();

    $this->postJson('/api/v1/account/two-step/confirm', ['code' => '12'])->assertUnprocessable();
    $this->postJson('/api/v1/account/two-step/confirm', ['code' => codeFor($secret)])
        ->assertOk()->assertJsonPath('data.two_step_enabled', true);

    // A new key can't quietly replace the one in use.
    $this->postJson('/api/v1/account/two-step/setup', ['current_password' => 'Password123!'])->assertConflict();

    // Turning it off needs a code too; the one just used has to have run out first.
    $this->travel(3)->minutes();
    $this->postJson('/api/v1/account/two-step/disable', ['current_password' => 'Password123!', 'code' => 'abcdef'])
        ->assertUnprocessable();
    expect($admin->fresh()->mfa_enabled)->toBeTrue();

    $this->postJson('/api/v1/account/two-step/disable', ['current_password' => 'Password123!', 'code' => codeFor($secret)])
        ->assertOk()->assertJsonPath('data.two_step_enabled', false);
    expect($admin->fresh()->mfa_secret)->toBeNull();
});

test('only platform admins can set it up', function (): void {
    $this->actingAs(User::factory()->create())
        ->postJson('/api/v1/account/two-step/setup', ['current_password' => 'password'])
        ->assertForbidden();
});

test('the server command turns it off for a lost phone, even with an unreadable key', function (): void {
    $admin = createSystemAdmin('two-step@courtflex.test');
    withTwoStep($admin);
    DB::table('users')->where('id', $admin->id)->update(['mfa_secret' => 'not-encrypted']);

    $this->artisan('admin:two-step', ['email' => $admin->email, '--disable' => true])->assertSuccessful();

    expect($admin->fresh()->mfa_enabled)->toBeFalse()->and($admin->fresh()->mfa_secret)->toBeNull();
    $this->artisan('admin:two-step', ['email' => User::factory()->create()->email])->assertFailed();
});

test('trying many emails from one address is slowed down', function (): void {
    foreach (range(1, 60) as $n) {
        $this->postJson('/api/v1/auth/login', ['email' => "person{$n}@example.test", 'password' => 'Spring2026!'])
            ->assertUnprocessable();
    }

    $this->postJson('/api/v1/auth/login', ['email' => 'person61@example.test', 'password' => 'Spring2026!'])
        ->assertTooManyRequests();
});
