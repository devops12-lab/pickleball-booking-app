<?php

use App\Models\PlatformPaymentMethod;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    Storage::fake(config('filesystems.upload_disk'));

    $adminRole = Role::where('name', 'system_admin')->firstOrFail();
    $adminTenant = Tenant::create([
        'name' => 'Platform Admin',
        'slug' => 'platform-admin',
        'business_email' => 'admin@courtflex.test',
        'status' => 'active',
    ]);

    $this->admin = User::create([
        'name' => 'Super Admin',
        'email' => 'admin@courtflex.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
    ]);
    TenantUser::create([
        'tenant_id' => $adminTenant->id,
        'user_id' => $this->admin->id,
        'role_id' => $adminRole->id,
        'status' => 'active',
    ]);

    $ownerRole = Role::where('name', 'owner')->firstOrFail();
    $this->tenant = Tenant::create([
        'name' => 'Metro Pickleball Club',
        'slug' => 'metro-pickleball',
        'business_email' => 'metro@courtflex.test',
        'status' => 'active',
    ]);
    $this->owner = User::create([
        'name' => 'Owner Alice',
        'email' => 'alice@metro.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
    ]);
    TenantUser::create([
        'tenant_id' => $this->tenant->id,
        'user_id' => $this->owner->id,
        'role_id' => $ownerRole->id,
        'status' => 'active',
    ]);
});

test('admin can create platform payment methods for subscriptions', function (): void {
    foreach (['cash', 'gcash', 'maya', 'qrph', 'bank_transfer'] as $type) {
        $this->actingAs($this->admin)
            ->postJson('/api/v1/admin/payment-methods', [
                'name' => 'Platform '.$type,
                'type' => $type,
                'account_name' => 'CourtFlex Inc.',
                'account_number' => '0917-'.rand(1000, 9999),
            ])
            ->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.is_active', true);
    }

    expect(PlatformPaymentMethod::query()->count())->toBe(5);
});

test('admin can list platform payment methods', function (): void {
    PlatformPaymentMethod::create(['name' => 'GCash', 'type' => 'gcash', 'account_name' => 'CourtFlex']);
    PlatformPaymentMethod::create(['name' => 'Cash', 'type' => 'cash']);

    $this->actingAs($this->admin)
        ->getJson('/api/v1/admin/payment-methods')
        ->assertOk()
        ->assertJsonCount(2, 'data');
});

test('admin can update a platform payment method', function (): void {
    $method = PlatformPaymentMethod::create(['name' => 'GCash', 'type' => 'gcash']);

    $this->actingAs($this->admin)
        ->patchJson("/api/v1/admin/payment-methods/{$method->id}", [
            'name' => 'GCash - Updated',
            'is_active' => false,
        ])
        ->assertOk()
        ->assertJsonPath('data.name', 'GCash - Updated')
        ->assertJsonPath('data.is_active', false);
});

test('admin can delete a platform payment method', function (): void {
    $method = PlatformPaymentMethod::create(['name' => 'Cash', 'type' => 'cash']);

    $this->actingAs($this->admin)
        ->deleteJson("/api/v1/admin/payment-methods/{$method->id}")
        ->assertOk();

    $this->assertDatabaseCount('platform_payment_methods', 0);
});

test('admin can attach a QR image to a platform payment method', function (): void {
    $this->actingAs($this->admin)
        ->post('/api/v1/admin/payment-methods', [
            'name' => 'GCash QR',
            'type' => 'gcash',
            'qr_image' => UploadedFile::fake()->image('qr.png', 400, 400),
        ], ['Accept' => 'application/json'])
        ->assertCreated()
        ->assertJsonStructure(['data' => ['qr_image_url']]);

    Storage::disk(config('filesystems.upload_disk'))
        ->assertExists(PlatformPaymentMethod::query()->firstOrFail()->qr_image);
});

test('non-admin cannot manage platform payment methods', function (): void {
    $this->actingAs($this->owner)
        ->postJson('/api/v1/admin/payment-methods', ['name' => 'Hack', 'type' => 'cash'])
        ->assertForbidden();

    $this->assertDatabaseCount('platform_payment_methods', 0);
});

test('owners can view active platform payment methods for subscription payments', function (): void {
    PlatformPaymentMethod::create(['name' => 'GCash', 'type' => 'gcash', 'is_active' => true]);
    PlatformPaymentMethod::create(['name' => 'Cash', 'type' => 'cash', 'is_active' => true]);
    PlatformPaymentMethod::create(['name' => 'Old Maya', 'type' => 'maya', 'is_active' => false]);

    $this->actingAs($this->owner)
        ->withHeader('X-Tenant-ID', (string) $this->tenant->id)
        ->getJson('/api/v1/owners/subscription/payment-methods')
        ->assertOk()
        ->assertJsonCount(2, 'data');
});

test('owners can load active payment channels for their subscription', function (): void {
    PlatformPaymentMethod::create(['name' => 'GCash', 'type' => 'gcash', 'is_active' => true, 'sort_order' => 1]);
    PlatformPaymentMethod::create(['name' => 'Bank transfer', 'type' => 'bank_transfer', 'is_active' => true, 'sort_order' => 2]);
    PlatformPaymentMethod::create(['name' => 'Old Maya', 'type' => 'maya', 'is_active' => false, 'sort_order' => 3]);

    $this->actingAs($this->owner)
        ->getJson("/api/v1/clubs/{$this->tenant->id}/subscription/payment-methods")
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.name', 'GCash')
        ->assertJsonPath('data.1.type', 'bank_transfer');
});

test('platform payment method types are validated', function (): void {
    $this->actingAs($this->admin)
        ->postJson('/api/v1/admin/payment-methods', [
            'name' => 'PayPal',
            'type' => 'paypal',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('type');

    $this->assertDatabaseCount('platform_payment_methods', 0);
});
