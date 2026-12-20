<?php

/**
 * Scenario L: Regression — verify existing compat routes still work.
 */

use App\Models\OpenPlaySession;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('compat open play index route still works', function (): void {
    OpenPlaySession::factory()->published()->create();

    $this->getJson('/api/v1/open-play')
        ->assertOk()
        ->assertJsonStructure(['data']);
});

test('compat open play show route still works', function (): void {
    $session = OpenPlaySession::factory()->published()->create();

    $this->getJson("/api/v1/open-play/{$session->id}")
        ->assertOk()
        ->assertJsonPath('data.id', (string) $session->id);
});

test('existing session show test: published session with past time is viewable', function (): void {
    $session = OpenPlaySession::factory()->create([
        'status' => 'published',
        'starts_at' => now()->subDays(2),
        'ends_at' => now()->subDays(2)->addHours(3),
    ]);

    $this->getJson("/api/v1/open-play/{$session->id}")
        ->assertOk()
        ->assertJsonPath('data.id', (string) $session->id);
});

test('existing session show test: cancelled session remains viewable', function (): void {
    $session = OpenPlaySession::factory()->create([
        'status' => 'cancelled',
        'status_reason' => 'Rain.',
        'starts_at' => now()->addDay(),
        'ends_at' => now()->addDay()->addHours(2),
    ]);

    $this->getJson("/api/v1/open-play/{$session->id}")
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');
});

test('new v2 dashboard endpoint requires authentication', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();

    $this->getJson("/api/v1/open-play/{$session->id}/dashboard")
        ->assertUnauthorized();
});

test('new v2 standings endpoint requires authentication', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create();

    $this->getJson("/api/v1/open-play/{$session->id}/standings")
        ->assertUnauthorized();
});

test('public live view endpoint works without authentication', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create([
        'slug' => 'regression-test-slug',
        'visibility' => 'public',
    ]);

    $this->getJson('/api/v1/public/open-play/regression-test-slug/live')
        ->assertOk()
        ->assertJsonStructure(['data' => ['session', 'courts']]);
});
