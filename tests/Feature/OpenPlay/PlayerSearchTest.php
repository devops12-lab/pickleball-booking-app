<?php

use App\Models\PlayerProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('player search finds players by email as well as name', function (): void {
    $host = User::factory()->create(['organizer_status' => 'approved']);

    $target = User::factory()->create([
        'name' => 'Alex Rivera',
        'email' => 'alex.rivera@example.test',
    ]);
    PlayerProfile::create(['user_id' => $target->id, 'display_name' => $target->name]);

    $other = User::factory()->create([
        'name' => 'Jordan Lee',
        'email' => 'jordan.lee@example.test',
    ]);
    PlayerProfile::create(['user_id' => $other->id, 'display_name' => $other->name]);

    $this->actingAs($host)
        ->getJson('/api/v1/players?search=alex.rivera')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', (string) $target->id);

    $this->actingAs($host)
        ->getJson('/api/v1/players?search=jordan')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', (string) $other->id);
});
