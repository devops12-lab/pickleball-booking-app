<?php

use App\Models\AppNotification;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Support\Compat\NotificationService;
use Database\Seeders\PlatformAdminSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(PlatformAdminSeeder::class);

    $this->tenant = Tenant::create([
        'name' => 'The Paddle Co. Court',
        'slug' => 'lapu-lapu-pickleball-club',
        'business_email' => 'hello@paddle.test',
        'status' => 'active',
    ]);

    $this->owner = User::create([
        'name' => 'Owner Bea',
        'email' => 'bea@paddle.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
    ]);

    $this->desk = User::create([
        'name' => 'Desk Carlo',
        'email' => 'carlo@paddle.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
    ]);

    $ownerRole = Role::where('name', 'owner')->firstOrFail();
    $staffRole = Role::where('name', 'staff')->firstOrFail();

    TenantUser::create([
        'tenant_id' => $this->tenant->id,
        'user_id' => $this->owner->id,
        'role_id' => $ownerRole->id,
        'status' => 'active',
    ]);

    TenantUser::create([
        'tenant_id' => $this->tenant->id,
        'user_id' => $this->desk->id,
        'role_id' => $staffRole->id,
        'status' => 'active',
    ]);

    $this->admin = databaseBackupAdmin();
});

test('venue staff receive an inbox row without a player profile', function (): void {
    expect(NotificationService::send(
        $this->owner->id,
        'bookings',
        'booking_created',
        'New court booking',
        'A player booked Court 1.',
    ))->toBeNull();

    $row = NotificationService::notify(
        $this->owner->id,
        'bookings',
        'booking_created',
        'New court booking',
        'A player booked Court 1.',
        '/bookings/12',
    );

    expect($row)->not->toBeNull()
        ->and($row->user_id)->toBe($this->owner->id)
        ->and($row->link)->toBe('/bookings/12');

    $this->actingAs($this->owner)
        ->getJson('/api/v1/notifications')
        ->assertOk()
        ->assertJsonPath('data.unread', 1)
        ->assertJsonPath('data.items.0.title', 'New court booking')
        ->assertJsonPath('data.items.0.category', 'bookings');
});

test('staff alerts reach the whole venue except whoever made the change', function (): void {
    NotificationService::notifyStaff(
        $this->tenant,
        $this->owner->id,
        'bookings',
        'booking_cancelled',
        'A booking was cancelled',
        'A player cancelled.',
        '/bookings/12',
    );

    expect(AppNotification::query()->where('user_id', $this->desk->id)->count())->toBe(1)
        ->and(AppNotification::query()->where('user_id', $this->owner->id)->count())->toBe(0);
});

test('platform alerts reach the Super Admins', function (): void {
    NotificationService::notifyAdmins(
        null,
        'platform',
        'backup_failed',
        'Database backup failed',
        'The backup of sqlite failed.',
        '/database-backups',
    );

    expect(AppNotification::query()->where('user_id', $this->admin->id)->count())->toBe(1);
});

test('the Super Admin reads their inbox on the admin endpoints only', function (): void {
    NotificationService::notify(
        $this->admin->id,
        'clubs',
        'venue_signup',
        'New venue signup',
        'The Paddle Co. Court is waiting for review.',
        '/venues/7',
    );

    $this->actingAs($this->admin)
        ->getJson('/api/v1/admin/notifications')
        ->assertOk()
        ->assertJsonPath('data.unread', 1)
        ->assertJsonPath('data.items.0.title', 'New venue signup');

    $this->actingAs($this->admin)
        ->postJson('/api/v1/admin/notifications/read-all')
        ->assertOk();

    $this->actingAs($this->admin)
        ->getJson('/api/v1/admin/notifications')
        ->assertOk()
        ->assertJsonPath('data.unread', 0);

    $this->actingAs($this->owner)
        ->getJson('/api/v1/admin/notifications')
        ->assertForbidden();
});
