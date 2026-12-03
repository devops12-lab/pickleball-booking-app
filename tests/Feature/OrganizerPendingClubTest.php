<?php

use App\Models\Club;
use App\Models\ClubMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

/**
 * A club is created as `pending_review`. Its owner must still see it in the
 * organizer area so they can set up plans while they wait; only hosting a
 * session waits for the Super Admin's approval.
 */
it('keeps a club waiting for review in the organizer list', function (): void {
    $organizer = User::create([
        'name' => 'Olive Organizer',
        'email' => 'olive@club.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
    ]);

    $club = Club::create([
        'creator_id' => $organizer->id,
        'name' => 'Pending Dinkers',
        'slug' => 'pending-dinkers',
        'status' => 'pending_review',
    ]);

    ClubMember::create([
        'club_id' => $club->id,
        'user_id' => $organizer->id,
        'role' => 'owner',
        'status' => 'active',
        'joined_at' => now(),
    ]);

    $this->actingAs($organizer)
        ->getJson('/api/v1/player/clubs')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.club.name', 'Pending Dinkers')
        ->assertJsonPath('data.0.club.status', 'pending_review')
        ->assertJsonPath('data.0.can_manage', true)
        ->assertJsonPath('data.0.can_host', false);
});
