<?php

use App\Models\AuditLog;
use App\Models\PlayerProfile;
use App\Models\Role;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantSubscription;
use App\Models\TenantUser;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->club = Tenant::create([
        'name' => 'Metro Pickleball Club',
        'slug' => 'metro-pickleball',
        'business_email' => 'metro@courtflex.test',
        'status' => 'active',
    ]);

    $this->owner = User::create([
        'name' => 'Olivia Owner',
        'email' => 'owner@metro.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
    ]);

    $this->staff = User::create([
        'name' => 'Sam Staff',
        'email' => 'sam@metro.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
    ]);

    TenantUser::create([
        'tenant_id' => $this->club->id,
        'user_id' => $this->owner->id,
        'role_id' => Role::where('name', 'owner')->firstOrFail()->id,
        'status' => 'active',
    ]);

    TenantUser::create([
        'tenant_id' => $this->club->id,
        'user_id' => $this->staff->id,
        'role_id' => Role::where('name', 'staff')->firstOrFail()->id,
        'status' => 'active',
    ]);

    $this->plan = SubscriptionPlan::create([
        'name' => 'Test Plan',
        'slug' => 'test-plan',
        'price' => 1499,
        'billing_interval' => 'monthly',
        'max_courts' => 4,
        'max_staff' => 3,
        'features' => ['court_booking'],
        'is_active' => true,
    ]);
    $this->subscription = TenantSubscription::create([
        'tenant_id' => $this->club->id,
        'subscription_plan_id' => $this->plan->id,
        'status' => 'active',
        'starts_at' => now()->subMonth(),
    ]);

    $this->newStaff = fn (string $email, string $role = 'frontdesk') => $this->actingAs($this->owner)
        ->postJson("/api/v1/clubs/{$this->club->id}/staff", [
            'name' => 'Ana Reyes',
            'email' => $email,
            'password' => 'Password123!',
            'staff_role' => $role,
        ]);
    $this->changeSignIn = fn (int|string $membership, array $data) => $this->actingAs($this->owner)
        ->putJson("/api/v1/clubs/{$this->club->id}/staff/{$membership}/credentials", $data);
    $this->signIn = function (string $email, string $password) {
        app('auth')->forgetGuards();

        return $this->postJson('/api/v1/staff/auth/login', [
            'email' => $email,
            'password' => $password,
            'tenant_id' => $this->club->id,
        ]);
    };
});

test('the owner creates an active front desk account with the password they set', function (): void {
    $this->actingAs($this->owner)
        ->postJson("/api/v1/clubs/{$this->club->id}/staff", [
            'name' => 'Ana Front Desk',
            'email' => 'ana@metro.test',
            'password' => 'Password123!',
        ])
        ->assertCreated()
        ->assertJsonPath('data.user.name', 'Ana Front Desk')
        ->assertJsonPath('data.role_key', 'staff')
        ->assertJsonPath('data.staff_role', 'frontdesk')
        ->assertJsonPath('data.status', 'active');

    $user = User::where('email', 'ana@metro.test')->firstOrFail();

    expect(Hash::check('Password123!', $user->password))->toBeTrue()
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->account_status)->toBe('active');

    $membership = TenantUser::where('tenant_id', $this->club->id)
        ->where('user_id', $user->id)
        ->with('role')
        ->firstOrFail();

    expect($membership->status)->toBe('active')
        ->and($membership->role->name)->toBe('staff');
});

test('only the owner can create staff accounts', function (): void {
    $this->actingAs($this->staff)
        ->postJson("/api/v1/clubs/{$this->club->id}/staff", [
            'name' => 'Ana Front Desk',
            'email' => 'ana@metro.test',
            'password' => 'Password123!',
        ])
        ->assertForbidden();
});

test('an existing CourtFlex email is not reused for a staff account', function (): void {
    $this->actingAs($this->owner)
        ->postJson("/api/v1/clubs/{$this->club->id}/staff", [
            'name' => 'Sam Again',
            'email' => 'sam@metro.test',
            'password' => 'Password123!',
        ])
        ->assertUnprocessable()
        ->assertJsonPath('errors.email.0', 'This email already has a CourtFlex account.');
});

test('the owner creates each staff role, and that person signs in with it', function (string $role): void {
    ($this->newStaff)('New@Metro.test', $role)
        ->assertCreated()
        ->assertJsonPath('data.staff_role', $role)
        ->assertJsonPath('data.can_update_sign_in', true)
        ->assertJsonMissingPath('data.user.password');

    ($this->signIn)('new@metro.test', 'Password123!')->assertOk();
})->with(['manager', 'frontdesk', 'scorer']);

test('staff accounts stop at the plan limit', function (): void {
    ($this->newStaff)('one@metro.test')->assertCreated();
    ($this->newStaff)('two@metro.test')->assertCreated();

    ($this->newStaff)('three@metro.test')
        ->assertForbidden()
        ->assertJsonPath('message', 'Your plan allows 3 staff accounts, and you have 3. Change plan or remove someone first.');

    expect(User::where('email', 'three@metro.test')->exists())->toBeFalse()
        ->and($this->club->tenantUsers()->count())->toBe(4);
});

test('a venue without a running subscription cannot add staff', function (): void {
    $this->subscription->update(['status' => 'expired']);

    ($this->newStaff)('one@metro.test')->assertForbidden();
});

test('the owner sets a new sign-in email and password for their staff', function (): void {
    $membership = ($this->newStaff)('ana@metro.test', 'scorer')->json('data.membership_id');
    $user = User::where('email', 'ana@metro.test')->firstOrFail();
    $user->createToken('staff-session');

    ($this->changeSignIn)($membership, [
        'email' => 'Ana.Reyes@metro.test',
        'password' => 'Fresh12345',
        'password_confirmation' => 'Fresh12345',
    ])
        ->assertOk()
        ->assertJsonPath('data.user.email', 'ana.reyes@metro.test')
        ->assertJsonPath('data.staff_role', 'scorer');

    expect($user->tokens()->count())->toBe(0);

    ($this->signIn)('ana.reyes@metro.test', 'Password123!')->assertUnauthorized();
    ($this->signIn)('ana.reyes@metro.test', 'Fresh12345')->assertOk();

    $audit = AuditLog::where('action', 'staff.credentials_changed')->firstOrFail();
    expect($audit->new_values['summary'])->toBe("Changed Ana Reyes's sign-in email and password")
        ->and($audit->toJson())->not->toContain('Fresh12345');
});

test('new sign-in details are checked', function (array $data, string $field): void {
    $membership = ($this->newStaff)('ana@metro.test')->json('data.membership_id');

    ($this->changeSignIn)($membership, $data)->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'weak password' => [['password' => 'short', 'password_confirmation' => 'short'], 'password'],
    'an email someone else has' => [['email' => 'sam@metro.test'], 'email'],
]);

test('an account used outside the venue keeps its own sign-in', function (Closure $use): void {
    $membership = ($this->newStaff)('ana@metro.test')->json('data.membership_id');
    $user = User::where('email', 'ana@metro.test')->firstOrFail();
    $use($user);

    $this->actingAs($this->owner)
        ->getJson("/api/v1/clubs/{$this->club->id}/staff")
        ->assertJsonPath('data.1.can_update_sign_in', false);

    ($this->changeSignIn)($membership, ['email' => 'taken@metro.test'])
        ->assertUnprocessable()
        ->assertJsonPath('message', TenantUser::SHARED_ACCOUNT_MESSAGE);

    $this->actingAs($this->owner)
        ->withHeader('X-Tenant-ID', (string) $this->club->id)
        ->putJson("/api/v1/owners/staff/{$user->id}/credentials", ['email' => 'taken@metro.test'])
        ->assertUnprocessable();

    expect($user->fresh()->email)->toBe('ana@metro.test');
})->with([
    'a player' => [fn (User $user) => PlayerProfile::create(['user_id' => $user->id, 'display_name' => 'Ana'])],
    'staff of a second venue' => [fn (User $user) => TenantUser::create([
        'tenant_id' => Tenant::create(['name' => 'Other', 'slug' => 'other', 'business_email' => 'o@courtflex.test', 'status' => 'active'])->id,
        'user_id' => $user->id,
        'role_id' => Role::where('name', 'staff')->firstOrFail()->id,
        'status' => 'active',
    ])],
    'an account from before the job' => [fn (User $user) => $user->forceFill(['created_at' => now()->subYear()])->save()],
    'an organizer' => [fn (User $user) => $user->update(['organizer_status' => 'approved'])],
]);

test('only the venue owner changes staff sign-in details, never their own', function (): void {
    $membership = ($this->newStaff)('ana@metro.test')->json('data.membership_id');
    $own = TenantUser::where('user_id', $this->owner->id)->firstOrFail()->id;
    $other = Tenant::create(['name' => 'Other', 'slug' => 'other', 'business_email' => 'o@courtflex.test', 'status' => 'active']);
    TenantUser::create([
        'tenant_id' => $other->id,
        'user_id' => $this->owner->id,
        'role_id' => Role::where('name', 'owner')->firstOrFail()->id,
        'status' => 'active',
    ]);

    ($this->changeSignIn)($own, ['email' => 'x@metro.test'])->assertNotFound();
    $this->actingAs($this->owner)
        ->putJson("/api/v1/clubs/{$other->id}/staff/{$membership}/credentials", ['email' => 'x@metro.test'])
        ->assertNotFound();
    $this->actingAs($this->staff)
        ->putJson("/api/v1/clubs/{$this->club->id}/staff/{$membership}/credentials", ['email' => 'x@metro.test'])
        ->assertForbidden();
});
