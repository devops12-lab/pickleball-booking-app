<?php

use App\Mail\CourtFlexMail;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Models\VenueProfile;
use App\Services\Mail\EmailSettingsService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    Mail::fake();

    app(EmailSettingsService::class)->save([
        'enabled' => true,
        'host' => 'smtp.test',
        'port' => 587,
        'username' => '',
        'encryption' => 'tls',
        'from_address' => 'no-reply@courtflex.test',
        'from_name' => 'CourtFlex',
    ]);

    $this->venue = Tenant::create([
        'name' => 'Harbour Pickleball',
        'slug' => 'harbour-pickleball',
        'business_email' => 'desk@harbour.test',
        'status' => 'active',
    ]);

    VenueProfile::create([
        'tenant_id' => $this->venue->id,
        'address' => '1 Harbour Rd',
        'city' => 'Cebu City',
        'province' => 'Cebu',
        'latitude' => 10.31,
        'longitude' => 123.98,
        'timezone' => 'Asia/Manila',
        'status' => 'pending_review',
        'submitted_at' => now(),
    ]);

    $this->owner = User::create([
        'name' => 'Olivia Owner',
        'email' => 'olivia@harbour.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
    ]);

    TenantUser::create([
        'tenant_id' => $this->venue->id,
        'user_id' => $this->owner->id,
        'role_id' => Role::where('name', 'owner')->firstOrFail()->id,
        'status' => 'active',
    ]);

    $this->admin = User::create([
        'name' => 'Administrator',
        'email' => 'admin@courtflex.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
    ]);

    TenantUser::create([
        'tenant_id' => $this->venue->id,
        'user_id' => $this->admin->id,
        'role_id' => Role::where('name', 'system_admin')->firstOrFail()->id,
        'status' => 'active',
    ]);
});

test('approving a venue emails the owner that it is ready to set up', function (): void {
    $this->actingAs($this->admin)
        ->postJson("/api/v1/admin/venues/{$this->venue->id}/decision", [
            'action' => 'approve',
        ])
        ->assertOk();

    Mail::assertSent(
        CourtFlexMail::class,
        fn (CourtFlexMail $mail): bool => $mail->hasTo('olivia@harbour.test')
            && str_contains($mail->subjectLine, 'Harbour Pickleball is approved')
            && str_contains($mail->lines[0], 'CourtFlex approved Harbour Pickleball')
            && str_contains((string) $mail->actionUrl, '/login?next=')
            && str_contains((string) $mail->actionUrl, rawurlencode('/owner/v/harbour-pickleball')),
    );
});

test('declining a venue sends no approval email', function (): void {
    $this->actingAs($this->admin)
        ->postJson("/api/v1/admin/venues/{$this->venue->id}/decision", [
            'action' => 'reject',
            'reason' => 'The pin is not on a real court yet.',
        ])
        ->assertOk();

    Mail::assertNothingSent();
});
