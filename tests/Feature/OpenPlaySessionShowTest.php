<?php

use App\Models\OpenPlaySession;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('a published session whose time has passed is still viewable', function (): void {
    $session = OpenPlaySession::factory()->create([
        'status' => 'published',
        'starts_at' => now()->subDays(2),
        'ends_at' => now()->subDays(2)->addHours(3),
    ]);

    $this->getJson("/api/v1/open-play/{$session->id}")
        ->assertOk()
        ->assertJsonPath('data.id', (string) $session->id)
        ->assertJsonPath('data.status', 'completed');
});

test('a cancelled session remains viewable', function (): void {
    $session = OpenPlaySession::factory()->create([
        'status' => 'cancelled',
        'status_reason' => 'Rain stopped play.',
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHours(2),
    ]);

    $this->getJson("/api/v1/open-play/{$session->id}")
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled')
        ->assertJsonPath('data.status_reason', 'Rain stopped play.');
});

test('a session awaiting approval is hidden from visitors', function (): void {
    $session = OpenPlaySession::factory()->create([
        'status' => 'pending_approval',
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHours(2),
    ]);

    $this->getJson("/api/v1/open-play/{$session->id}")
        ->assertNotFound()
        ->assertJsonPath('message', 'Session not found.');
});
