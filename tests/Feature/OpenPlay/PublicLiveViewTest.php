<?php

use App\Models\OpenPlayCourtAllocation;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Services\OpenPlay\ShareService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('public live view returns session info for a public session', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create([
        'slug' => 'friday-dinks-abc123',
        'visibility' => 'public',
    ]);

    $this->getJson('/api/v1/public/open-play/friday-dinks-abc123/live')
        ->assertOk()
        ->assertJsonPath('data.session.title', $session->title)
        ->assertJsonPath('data.session.is_live', true);
});

test('public live view blocks access to private sessions without token', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create([
        'slug' => 'private-session-xyz',
        'visibility' => 'private',
        'share_token' => 'secret123',
    ]);

    $this->getJson('/api/v1/public/open-play/private-session-xyz/live')
        ->assertNotFound();
});

test('public live view allows access to private sessions with correct token', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create([
        'slug' => 'private-session-xyz',
        'visibility' => 'private',
        'share_token' => 'secret123',
    ]);

    $this->getJson('/api/v1/public/open-play/private-session-xyz/live?token=secret123')
        ->assertOk()
        ->assertJsonPath('data.session.title', $session->title);
});

test('public live view returns all required sections', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create([
        'slug' => 'full-view-test',
        'visibility' => 'public',
    ]);

    $this->getJson('/api/v1/public/open-play/full-view-test/live')
        ->assertOk()
        ->assertJsonStructure([
            'data' => [
                'session',
                'courts',
                'up_next',
                'queue',
                'standings',
                'recent_results',
            ],
        ]);
});

test('share service generates url and qr payload', function (): void {
    $session = OpenPlaySession::factory()->create([
        'title' => 'Morning Mixer',
        'visibility' => 'public',
    ]);

    $service = app(ShareService::class);
    $payload = $service->qrPayload($session);

    expect($payload)->toHaveKeys(['url', 'slug', 'session_id'])
        ->and($payload['session_id'])->toBe($session->id)
        ->and($session->fresh()->slug)->not->toBeNull();
});

test('share service generates private url with token', function (): void {
    $session = OpenPlaySession::factory()->create([
        'title' => 'Private Session',
        'visibility' => 'private',
    ]);

    $service = app(ShareService::class);
    $url = $service->privateUrl($session);

    expect($url)->toContain('token=')
        ->and($session->fresh()->share_token)->not->toBeNull();
});

test('share service can access validates token for private sessions', function (): void {
    $session = OpenPlaySession::factory()->create([
        'visibility' => 'private',
        'share_token' => 'my-secret',
    ]);

    $service = app(ShareService::class);

    expect($service->canAccess($session, 'my-secret'))->toBeTrue()
        ->and($service->canAccess($session, 'wrong-token'))->toBeFalse()
        ->and($service->canAccess($session, null))->toBeFalse();
});

test('public live view up next skips the match already on a court', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create([
        'slug' => 'up-next-test',
        'visibility' => 'public',
    ]);

    $p1 = OpenPlayParticipant::factory()->waiting()->create(['open_play_session_id' => $session->id]);
    $p2 = OpenPlayParticipant::factory()->waiting()->create(['open_play_session_id' => $session->id]);

    $onCourt = $session->matches()->create([
        'team_a' => [$p1->id],
        'team_b' => [$p2->id],
        'status' => 'called',
    ]);

    OpenPlayCourtAllocation::factory()->inPlay()->create([
        'open_play_session_id' => $session->id,
        'current_match_id' => $onCourt->id,
    ]);

    $this->getJson('/api/v1/public/open-play/up-next-test/live')
        ->assertOk()
        ->assertJsonCount(0, 'data.up_next');
});

test('share links point at the player live board and keep the token', function (): void {
    $session = OpenPlaySession::factory()->create([
        'title' => 'Share Test',
        'visibility' => 'private',
    ]);

    $service = app(ShareService::class);
    $base = rtrim((string) config('app.frontend_url'), '/');

    expect($service->liveUrl($session))->toBe("{$base}/live/{$session->slug}")
        ->not->toContain('/public/open-play/');

    expect($service->privateUrl($session))
        ->toBe("{$base}/live/{$session->slug}?token={$session->fresh()->share_token}");
});
