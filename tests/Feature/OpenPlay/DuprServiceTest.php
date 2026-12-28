<?php

use App\Jobs\SubmitDuprMatch;
use App\Models\OpenPlayDuprSubmission;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\PlayerProfile;
use App\Models\User;
use App\Rules\DuprChoice;
use App\Services\OpenPlay\DuprService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;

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
    config(['dupr.enabled' => true, 'dupr.api_key' => 'key', 'dupr.api_url' => 'https://api.dupr.test/v1', 'dupr.eligible_formats' => ['doubles', 'singles']]);

    $session = OpenPlaySession::factory()->inProgress()->create([
        'dupr_enabled' => true,
        'is_ranked' => true,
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

    // Someone who is no longer in the session can't be matched to a DUPR account.
    $match->update(['team_b' => [$p2->id, 999999]]);
    expect($service->isEligible($match->fresh()))->toBeFalse();

    // Casual results stay out, and so does everything while no key is set.
    $match->update(['team_b' => [$p2->id]]);
    $session->update(['is_ranked' => false]);
    expect($service->isEligible($match->fresh()))->toBeFalse();
    $session->update(['is_ranked' => true]);
    config(['dupr.api_key' => null]);
    expect($service->isEligible($match->fresh()))->toBeFalse();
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

test('a result DUPR may already have is never sent again', function (mixed $answer): void {
    Http::fake(['*/matches' => $answer]);
    config(['dupr.enabled' => true, 'dupr.api_key' => 'key', 'dupr.api_url' => 'https://api.dupr.test/v1']);

    $session = OpenPlaySession::factory()->inProgress()->create(['is_ranked' => true, 'dupr_enabled' => true]);
    $players = OpenPlayParticipant::factory()->count(2)->create(['open_play_session_id' => $session->id]);
    $players->each(fn (OpenPlayParticipant $p) => PlayerProfile::query()->updateOrCreate(['user_id' => $p->user_id], ['display_name' => 'P', 'dupr_id' => "D-{$p->id}"]));
    $match = $session->matches()->create([
        'team_a' => [$players[0]->id], 'team_b' => [$players[1]->id], 'status' => 'completed',
        'winner_side' => 0, 'score' => '11-5', 'ended_at' => now(), 'round_number' => 1, 'match_number' => 1,
    ]);

    SubmitDuprMatch::dispatchSync($match->id);
    SubmitDuprMatch::dispatchSync($match->id);

    Http::assertSentCount(1);
    expect(OpenPlayDuprSubmission::query()->sole())
        ->status->toBe('unconfirmed')
        ->submitted_at->toBeNull()
        ->last_error->not->toContain('secret');
})->with([
    'no answer' => fn () => Http::failedConnection('secret host'),
    'a server error' => fn () => Http::response('secret trace', 502),
    'a success with no match ID' => fn () => Http::response(['ok' => true]),
]);

test('a session can be DUPR-rated only while DUPR is connected and its results count', function (): void {
    $session = OpenPlaySession::factory()->create(['is_ranked' => true, 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHours(2)]);
    $rule = fn (array $data): bool => Validator::make($data, ['dupr_enabled' => [new DuprChoice]])->passes();

    config(['dupr.enabled' => false]);
    $this->actingAs(User::query()->findOrFail($session->host_id))
        ->patchJson("/api/v1/open-play/{$session->id}", ['dupr_enabled' => true])
        ->assertUnprocessable()->assertJsonPath('errors.dupr_enabled.0', "DUPR isn't connected to CourtFlex yet, so results can't be sent there.");
    $this->getJson("/api/v1/open-play/{$session->id}")->assertOk()->assertJsonPath('data.dupr', ['available' => false, 'enabled' => false]);
    expect($rule(['dupr_enabled' => false]))->toBeTrue();

    config(['dupr.enabled' => true, 'dupr.api_key' => 'key', 'dupr.api_url' => 'https://api.dupr.test/v1']);
    expect($rule(['dupr_enabled' => true, 'is_ranked' => true]))->toBeTrue()
        ->and($rule(['dupr_enabled' => true, 'is_ranked' => false]))->toBeFalse();
});
