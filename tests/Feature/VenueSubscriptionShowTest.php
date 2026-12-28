<?php

use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('a venue with no plan yet answers with nothing instead of an error', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $venue = Tenant::factory()->create(['status' => 'active']);
    $owner = User::factory()->create(['account_status' => 'active']);
    TenantUser::factory()->owner()->create(['tenant_id' => $venue->id, 'user_id' => $owner->id]);

    $this->actingAs($owner)->getJson("/api/v1/clubs/{$venue->id}/subscription")
        ->assertOk()
        ->assertJsonPath('data', null)
        ->assertJsonPath('message', 'This club has no subscription yet.');
});
