<?php

use App\Models\AuditLog;
use App\Models\Club;
use App\Models\ClubMember;
use App\Models\Court;
use App\Models\Facility;
use App\Models\OpenPlayFeePayment;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\OrganizerApplication;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use Database\Seeders\PlatformAdminSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(PlatformAdminSeeder::class);

    $this->ownerRole = Role::where('name', 'owner')->first();

    $this->venue = Tenant::create([
        'name' => 'Harbor Courts',
        'slug' => 'harbor-courts',
        'business_email' => 'hello@harbor.test',
        'status' => 'active',
    ]);

    $this->owner = User::create([
        'name' => 'Owen Organizer',
        'email' => 'owen@harbor.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
        'organizer_status' => 'approved',
        'organizer_approved_at' => now(),
    ]);

    TenantUser::create([
        'tenant_id' => $this->venue->id,
        'user_id' => $this->owner->id,
        'role_id' => $this->ownerRole->id,
        'status' => 'active',
    ]);

    $this->player = User::create([
        'name' => 'Paula Player',
        'email' => 'paula@player.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
    ]);

    $facility = Facility::create([
        'tenant_id' => $this->venue->id,
        'name' => 'Harbor Center',
        'slug' => 'harbor-center',
        'address' => '1 Harbor Road',
        'city' => 'Cebu City',
        'is_active' => true,
    ]);

    $this->court = Court::create([
        'facility_id' => $facility->id,
        'tenant_id' => $this->venue->id,
        'name' => 'Court 1',
        'hourly_rate' => 400.00,
        'is_active' => true,
    ]);

    $this->club = Club::create([
        'tenant_id' => $this->venue->id,
        'creator_id' => $this->owner->id,
        'name' => 'Harbor Dinkers',
        'slug' => 'harbor-dinkers',
        'privacy' => 'public',
        'max_members' => 30,
    ]);

    ClubMember::create([
        'club_id' => $this->club->id,
        'user_id' => $this->owner->id,
        'role' => 'owner',
        'status' => 'active',
    ]);

    $this->session = OpenPlaySession::create([
        'tenant_id' => $this->venue->id,
        'organizer_type' => 'community',
        'organizer_id' => $this->club->id,
        'host_id' => $this->owner->id,
        'court_id' => $this->court->id,
        'title' => 'Thursday Night Rally',
        'starts_at' => now()->addDays(3),
        'ends_at' => now()->addDays(3)->addHours(2),
        'registration_deadline' => now()->addDays(2),
        'max_participants' => 12,
        'status' => 'published',
    ]);

    $this->admin = User::where('email', 'admin@courtflex.test')->first();
});

function tokenFor(User $user, string $name): array
{
    return ['Authorization' => 'Bearer '.$user->createToken($name)->plainTextToken];
}

it('lets a club owner delete their own club and its hosted sessions', function (): void {
    $this->withHeaders(tokenFor($this->owner, 'club-delete'))
        ->deleteJson("/api/v1/communities/{$this->club->id}")
        ->assertOk()
        ->assertJsonPath('data.deleted', true);

    expect(Club::query()->find($this->club->id))->toBeNull()
        ->and(OpenPlaySession::query()->find($this->session->id))->toBeNull()
        ->and(ClubMember::query()->where('club_id', $this->club->id)->count())->toBe(0);
});

it('keeps a club that has payments on record', function (): void {
    OpenPlayFeePayment::query()->create([
        'open_play_session_id' => $this->session->id,
        'kind' => 'session_fee',
        'amount' => 100,
        'method' => 'cash',
        'status' => 'confirmed',
        'received_at' => now(),
    ]);

    $this->withHeaders(tokenFor($this->owner, 'club-delete'))
        ->deleteJson("/api/v1/communities/{$this->club->id}")
        ->assertConflict();

    expect(Club::query()->find($this->club->id))->not->toBeNull()
        ->and(OpenPlayFeePayment::query()->count())->toBe(1);
});

it('refuses club deletion from someone who does not manage it', function (): void {
    $this->withHeaders(tokenFor($this->player, 'club-delete-denied'))
        ->deleteJson("/api/v1/communities/{$this->club->id}")
        ->assertStatus(403);

    expect(Club::query()->find($this->club->id))->not->toBeNull();
});

it('lets a super admin delete a club with a reason and writes the audit log', function (): void {
    $this->withHeaders(tokenFor($this->admin, 'admin-club-delete'))
        ->deleteJson("/api/v1/admin/clubs/{$this->club->id}", ['reason' => 'Duplicate of another club'])
        ->assertOk()
        ->assertJsonPath('data.deleted', true);

    expect(Club::query()->find($this->club->id))->toBeNull();

    $audit = AuditLog::query()->where('action', 'club.deleted')->latest('id')->first();
    expect($audit)->not->toBeNull()
        ->and($audit->entity_type)->toBe('club')
        ->and($audit->new_values['reason'])->toBe('Duplicate of another club');
});

it('requires a reason when a super admin deletes a club', function (): void {
    $this->withHeaders(tokenFor($this->admin, 'admin-club-delete-no-reason'))
        ->deleteJson("/api/v1/admin/clubs/{$this->club->id}")
        ->assertStatus(422);

    expect(Club::query()->find($this->club->id))->not->toBeNull();
});

it('lets a session organizer delete an upcoming session without money on record', function (): void {
    $this->withHeaders(tokenFor($this->owner, 'session-delete'))
        ->deleteJson("/api/v1/open-play/{$this->session->id}")
        ->assertOk();

    expect(OpenPlaySession::query()->find($this->session->id))->toBeNull();
});

it('keeps sessions that already have a fee payment and asks the organizer to cancel instead', function (): void {
    $participant = OpenPlayParticipant::create([
        'open_play_session_id' => $this->session->id,
        'user_id' => $this->player->id,
        'status' => 'registered',
    ]);

    OpenPlayFeePayment::create([
        'open_play_session_id' => $this->session->id,
        'open_play_participant_id' => $participant->id,
        'kind' => 'session_fee',
        'payer_id' => $this->player->id,
        'amount' => 150.00,
        'method' => 'cash',
        'received_by' => $this->owner->id,
        'received_at' => now(),
    ]);

    $this->withHeaders(tokenFor($this->owner, 'session-delete-with-money'))
        ->deleteJson("/api/v1/open-play/{$this->session->id}")
        ->assertStatus(409);

    expect(OpenPlaySession::query()->find($this->session->id))->not->toBeNull();
});

it('refuses session deletion from someone who does not run it', function (): void {
    $this->withHeaders(tokenFor($this->player, 'session-delete-denied'))
        ->deleteJson("/api/v1/open-play/{$this->session->id}")
        ->assertStatus(403);

    expect(OpenPlaySession::query()->find($this->session->id))->not->toBeNull();
});

it('lets a super admin edit an account and closes it on delete', function (): void {
    $headers = tokenFor($this->admin, 'admin-user-manage');

    $this->withHeaders($headers)
        ->patchJson("/api/v1/admin/users/{$this->player->id}", [
            'name' => 'Paula P. Player',
            'email' => 'paula.updated@player.test',
            'phone' => '0917 000 1234',
        ])
        ->assertOk()
        ->assertJsonPath('data.name', 'Paula P. Player')
        ->assertJsonPath('data.email', 'paula.updated@player.test');

    $this->withHeaders($headers)
        ->deleteJson("/api/v1/admin/users/{$this->player->id}")
        ->assertOk();

    $fresh = $this->player->fresh();
    expect($fresh->account_status)->toBe('deleted')
        ->and($fresh->email)->not->toBe('paula.updated@player.test')
        ->and($fresh->getRawOriginal('name'))->toBe('Deleted account')
        ->and($fresh->isActive())->toBeFalse();

    $this->withHeaders($headers)
        ->getJson('/api/v1/admin/users?q=paula')
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

it('shows an approved organizer as an organizer before they have a venue', function (): void {
    $headers = tokenFor($this->admin, 'admin-user-organizer-role');

    $organizer = User::create([
        'name' => 'Solo Organizer',
        'email' => 'solo@organizer.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
        'organizer_status' => 'approved',
    ]);

    $this->withHeaders($headers)
        ->getJson("/api/v1/admin/users/{$organizer->id}")
        ->assertOk()
        ->assertJsonPath('data.roles', ['organizer'])
        ->assertJsonPath('data.venue_roles', []);

    $pending = User::create([
        'name' => 'Waiting Organizer',
        'email' => 'waiting@organizer.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'pending',
        'organizer_status' => 'pending',
    ]);

    $this->withHeaders($headers)
        ->getJson("/api/v1/admin/users/{$pending->id}")
        ->assertOk()
        ->assertJsonPath('data.roles', []);
});

it('drops an organizer application from the queue when the account is deleted', function (): void {
    $headers = tokenFor($this->admin, 'organizer-queue-deleted-account');

    $applicant = User::create([
        'name' => 'Solo Organizer',
        'email' => 'solo@organizer.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
        'organizer_status' => 'approved',
    ]);

    OrganizerApplication::create([
        'user_id' => $applicant->id,
        'community_name' => 'Solo Dinkers',
        'community_type' => 'club',
        'city' => 'Manila',
        'province' => 'Metro Manila',
        'about' => 'Nightly open play in Manila.',
        'status' => 'approved',
        'reviewed_by' => $this->admin->id,
        'reviewed_at' => now(),
    ]);

    $this->withHeaders($headers)
        ->getJson('/api/v1/admin/organizer-applications?status=approved')
        ->assertOk()
        ->assertJsonCount(1, 'data.applications')
        ->assertJsonPath('data.counts.approved', 1);

    $this->withHeaders($headers)
        ->deleteJson("/api/v1/admin/users/{$applicant->id}")
        ->assertOk();

    $this->withHeaders($headers)
        ->getJson('/api/v1/admin/organizer-applications?status=approved')
        ->assertOk()
        ->assertJsonCount(0, 'data.applications')
        ->assertJsonPath('data.counts.approved', 0);

    // The history is kept: the row still exists, it just leaves the queue.
    expect(OrganizerApplication::query()->where('user_id', $applicant->id)->exists())->toBeTrue();
});

it('refuses to delete a super admin or your own account', function (): void {
    $headers = tokenFor($this->admin, 'admin-user-delete-guards');

    $this->withHeaders($headers)
        ->deleteJson("/api/v1/admin/users/{$this->admin->id}")
        ->assertStatus(409);

    $other = User::create([
        'name' => 'Second Admin',
        'email' => 'second-admin@courtflex.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
    ]);
    $adminTenant = Tenant::where('slug', 'platform-admin')->first();
    $adminRole = Role::where('name', 'admin')->first();
    TenantUser::create([
        'tenant_id' => $adminTenant->id,
        'user_id' => $other->id,
        'role_id' => $adminRole->id,
        'status' => 'active',
    ]);

    $this->withHeaders($headers)
        ->deleteJson("/api/v1/admin/users/{$other->id}")
        ->assertStatus(409);

    expect($other->fresh()->account_status)->toBe('active');
});

it('refuses every change an admin tries to make to a system admin account', function (string $method, string $path, array $body): void {
    $sysadmin = createSysadmin();
    $before = $sysadmin->only(['name', 'email', 'account_status']);

    $this->withHeaders(tokenFor($this->admin, 'admin-sysadmin-guard'))
        ->json($method, "/api/v1/admin/users/{$sysadmin->id}{$path}", $body)
        ->assertForbidden()
        ->assertJsonPath('message', "Only a System Admin can change a System Admin's account.");

    expect($sysadmin->fresh()->only(['name', 'email', 'account_status']))->toBe($before)
        ->and(DB::table('password_reset_tokens')->where('email', $sysadmin->email)->exists())->toBeFalse();
})->with([
    'edit their email' => ['PATCH', '', ['name' => 'Taken Over', 'email' => 'attacker@example.test']],
    'send a reset link' => ['POST', '/password-reset', []],
    'suspend' => ['PATCH', '/status', ['status' => 'suspended', 'reason' => 'Trying to lock them out']],
    'delete' => ['DELETE', '', ['reason' => 'Trying to remove them']],
]);

it("refuses to change another admin's email but lets them fix their own", function (): void {
    $other = createSystemAdmin('second-admin@courtflex.test', 'Second Admin');
    $headers = tokenFor($this->admin, 'admin-peer-email');

    $this->withHeaders($headers)
        ->patchJson("/api/v1/admin/users/{$other->id}", ['email' => 'attacker@example.test'])
        ->assertUnprocessable()
        ->assertJsonPath('errors.email.0', "Only a System Admin can change another admin's email.");

    $this->withHeaders($headers)
        ->patchJson("/api/v1/admin/users/{$other->id}", ['name' => 'Second Admin Renamed'])
        ->assertOk();

    $this->withHeaders($headers)
        ->patchJson("/api/v1/admin/users/{$this->admin->id}", ['email' => 'new-admin@courtflex.test'])
        ->assertOk();

    expect($other->fresh()->email)->toBe('second-admin@courtflex.test')
        ->and($other->fresh()->name)->toBe('Second Admin Renamed')
        ->and($this->admin->fresh()->email)->toBe('new-admin@courtflex.test');
});
