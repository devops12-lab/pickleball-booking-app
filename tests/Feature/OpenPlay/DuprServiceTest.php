<?php

use App\Models\OpenPlayDuprSubmission;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\PlayerProfile;
use App\Services\OpenPlay\DuprService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

test('match is not eligible when dupr is disabled', function (): void {
    config(['dupr.enabled' => false]);

    $session = OpenPlaySession::factory()->inProgress()->create(['dupr_enabled' => true]);
    $match = $session->matches()->create([
        'team_a' => [1],
        'team_b' => [2],
        'status' => 'completed',
        'winner_side' => 0,
        'score' => '11-5',
        'round_number' => 1,
        'match_number' => 1,
    ]);

    $service = new DuprService;
    expect($service->isEligible($match))->toBeFalse();
});

test('match is not eligible when session dupr_enabled is false', function (): void {
    config(['dupr.enabled' => true]);

    $session = OpenPlaySession::factory()->inProgress()->create(['dupr_enabled' => false]);
    $match = $session->matches()->create([
        'team_a' => [1],
        'team_b' => [2],
        'status' => 'completed',
        'winner_side' => 0,
        'score' => '11-5',
        'round_number' => 1,
        'match_number' => 1,
    ]);

    $service = new DuprService;
    expect($service->isEligible($match))->toBeFalse();
});

test('match is not eligible when players lack dupr ids', function (): void {
    config(['dupr.enabled' => true]);

    $session = OpenPlaySession::factory()->inProgress()->create(['dupr_enabled' => true]);
    $p1 = OpenPlayParticipant::factory()->create(['open_play_session_id' => $session->id]);
    $p2 = OpenPlayParticipant::factory()->create(['open_play_session_id' => $session->id]);

    $match = $session->matches()->create([
        'team_a' => [$p1->id],
        'team_b' => [$p2->id],
        'status' => 'completed',
        'winner_side' => 0,
        'score' => '11-5',
        'round_number' => 1,
        'match_number' => 1,
    ]);

    $service = new DuprService;
    expect($service->isEligible($match))->toBeFalse();
});

test('match is eligible when all conditions are met', function (): void {
    config(['dupr.enabled' => true, 'dupr.eligible_formats' => ['doubles', 'singles']]);

    $session = OpenPlaySession::factory()->inProgress()->create([
        'dupr_enabled' => true,
        'play_mode' => 'doubles',
    ]);

    $p1 = OpenPlayParticipant::factory()->create(['open_play_session_id' => $session->id]);
    $p2 = OpenPlayParticipant::factory()->create(['open_play_session_id' => $session->id]);

    // Create DUPR IDs for both players
    PlayerProfile::query()->updateOrCreate(
        ['user_id' => $p1->user_id],
        ['display_name' => 'Player One', 'dupr_id' => 'DUPR-001'],
    );
    PlayerProfile::query()->updateOrCreate(
        ['user_id' => $p2->user_id],
        ['display_name' => 'Player Two', 'dupr_id' => 'DUPR-002'],
    );

    $match = $session->matches()->create([
        'team_a' => [$p1->id],
        'team_b' => [$p2->id],
        'status' => 'completed',
        'winner_side' => 0,
        'score' => '11-5',
        'round_number' => 1,
        'match_number' => 1,
    ]);

    $service = new DuprService;
    expect($service->isEligible($match))->toBeTrue();
});

test('build payload returns correct structure', function (): void {
    $session = OpenPlaySession::factory()->inProgress()->create([
        'title' => 'Friday Dinks',
        'play_mode' => 'doubles',
    ]);

    $p1 = OpenPlayParticipant::factory()->create(['open_play_session_id' => $session->id]);
    $p2 = OpenPlayParticipant::factory()->create(['open_play_session_id' => $session->id]);

    $match = $session->matches()->create([
        'team_a' => [$p1->id],
        'team_b' => [$p2->id],
        'status' => 'completed',
        'winner_side' => 0,
        'score' => '11-5',
        'ended_at' => now(),
        'round_number' => 1,
        'match_number' => 1,
    ]);

    $service = new DuprService;
    $payload = $service->buildPayload($match);

    expect($payload)->toHaveKeys([
        'match_type',
        'match_source',
        'event_name',
        'played_at',
        'team_1',
        'team_2',
        'score',
        'winner',
    ])
        ->and($payload['match_source'])->toBe('courtflex')
        ->and($payload['event_name'])->toBe('Friday Dinks')
        ->and($payload['winner'])->toBe(1);
});

test('submit sends request to dupr api and records submission', function (): void {
    Http::fake([
        '*/matches' => Http::response([
            'match_id' => 'DUPR-MATCH-123',
            'status' => 'submitted',
        ]),
    ]);

    config(['dupr.enabled' => true, 'dupr.api_key' => 'test-key', 'dupr.api_url' => 'https://api.dupr.test/v1']);

    $session = OpenPlaySession::factory()->inProgress()->create();
    $match = $session->matches()->create([
        'team_a' => [1],
        'team_b' => [2],
        'status' => 'completed',
        'winner_side' => 0,
        'score' => '11-5',
        'ended_at' => now(),
        'round_number' => 1,
        'match_number' => 1,
    ]);

    $service = new DuprService;
    $submission = $service->submit($match);

    expect($submission->status)->toBe('submitted')
        ->and($submission->dupr_match_id)->toBe('DUPR-MATCH-123')
        ->and($submission->submitted_at)->not->toBeNull();

    Http::assertSent(fn ($request) => str_contains($request->url(), '/matches'));
});

test('submit handles api failure gracefully', function (): void {
    Http::fake([
        '*/matches' => Http::response(['error' => 'Invalid API key'], 401),
    ]);

    config(['dupr.enabled' => true, 'dupr.api_key' => 'bad-key', 'dupr.api_url' => 'https://api.dupr.test/v1']);

    $session = OpenPlaySession::factory()->inProgress()->create();
    $match = $session->matches()->create([
        'team_a' => [1],
        'team_b' => [2],
        'status' => 'completed',
        'winner_side' => 0,
        'score' => '11-5',
        'ended_at' => now(),
        'round_number' => 1,
        'match_number' => 1,
    ]);

    $service = new DuprService;
    $submission = $service->submit($match);

    expect($submission->status)->toBe('failed')
        ->and($submission->last_error)->not->toBeNull();
});

test('duplicate submission prevention via unique constraint', function (): void {
    Http::fake([
        '*/matches' => Http::response(['match_id' => 'DUPR-1']),
    ]);

    config(['dupr.enabled' => true, 'dupr.api_key' => 'key', 'dupr.api_url' => 'https://api.dupr.test/v1']);

    $session = OpenPlaySession::factory()->inProgress()->create();
    $match = $session->matches()->create([
        'team_a' => [1],
        'team_b' => [2],
        'status' => 'completed',
        'winner_side' => 0,
        'score' => '11-5',
        'ended_at' => now(),
        'round_number' => 1,
        'match_number' => 1,
    ]);

    $service = new DuprService;
    $sub1 = $service->submit($match);
    $sub2 = $service->submit($match);

    // Should update the same record, not create a duplicate
    expect($sub1->id)->toBe($sub2->id);
    expect(OpenPlayDuprSubmission::where('open_play_match_id', $match->id)->count())->toBe(1);
});
