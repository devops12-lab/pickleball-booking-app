<?php

use App\Models\OpenPlaySession;
use App\Models\Tenant;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->venueA = Tenant::create([
        'name' => 'Harbor Courts',
        'slug' => 'harbor-courts',
        'business_email' => 'a@harbor.test',
        'status' => 'active',
    ]);

    $this->venueB = Tenant::create([
        'name' => 'Riverside Courts',
        'slug' => 'riverside-courts',
        'business_email' => 'b@riverside.test',
        'status' => 'active',
    ]);

    $this->sessionA = OpenPlaySession::factory()->published()->create([
        'tenant_id' => $this->venueA->id,
        'title' => 'Harbor Night',
    ]);

    $this->sessionB = OpenPlaySession::factory()->published()->create([
        'tenant_id' => $this->venueB->id,
        'title' => 'Riverside Night',
    ]);
});

it('scopes the session list to the X-Tenant-ID header', function (): void {
    $response = $this->getJson('/api/v1/open-play?scope=upcoming', ['X-Tenant-ID' => (string) $this->venueA->id])
        ->assertOk()
        ->assertJsonCount(1, 'data');

    expect($response->json('data.0.id'))->toBe((string) $this->sessionA->id);
});

it('accepts the tenant slug in X-Tenant-ID', function (): void {
    $this->getJson('/api/v1/open-play?scope=upcoming', ['X-Tenant-ID' => 'riverside-courts'])
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', (string) $this->sessionB->id);
});

it('returns all sessions when no tenant header is sent', function (): void {
    $this->getJson('/api/v1/open-play?scope=upcoming')
        ->assertOk()
        ->assertJsonCount(2, 'data');
});

it('rejects an unknown tenant header', function (): void {
    $this->getJson('/api/v1/open-play?scope=upcoming', ['X-Tenant-ID' => 'nope'])
        ->assertStatus(404);
});
