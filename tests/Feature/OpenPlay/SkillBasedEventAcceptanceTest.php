<?php

use App\Enums\MatchLifecycleStatus;
use App\Models\AppNotification;
use App\Models\Booking;
use App\Models\MatchResultSubmission;
use App\Models\OpenPlayFeePayment;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\OrganizerPaymentMethod;
use App\Models\Payment;
use App\Models\PlayerProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

use function Pest\Laravel\travel;
use function Pest\Laravel\travelTo;

uses(RefreshDatabase::class);

const EVENT_LEVELS = ['Court 1' => 'beginner', 'Court 2' => 'novice', 'Court 3' => 'intermediate', 'Court 4' => 'advanced'];

function eventAccount(string $name, ?string $level = null): User
{
    $user = User::factory()->create(['name' => $name, 'account_status' => 'active', 'email_verified_at' => now()]);
    PlayerProfile::query()->updateOrCreate(['user_id' => $user->id], ['display_name' => $name, 'skill_level' => $level ?? 'intermediate']);

    return $user;
}

/** Calls the API as somebody, a second after the call before, so request limits stay out of the way. */
function callAs(User $user, string $method, string $path, array $body = [], string $device = 'browser')
{
    travel(1)->seconds();

    return test()->actingAs($user, 'sanctum')->withHeader('X-Device-Id', $device)->json($method, "/api/v1/{$path}", $body);
}

/** @return Collection<int, OpenPlayMatch> The matches on court now, by court name. */
function onCourtNow(OpenPlaySession $session): Collection
{
    return $session->matches()->with('court')->whereIn('status', ['called', 'in_progress'])->get()->toBase()->keyBy(fn (OpenPlayMatch $match): string => $match->court->name);
}

test('Friday Night Skill-Based Pickleball Open Play, from an outside place to the final results', function (): void {
    Storage::fake('local');
    travelTo(Carbon::parse('2026-12-01 08:00:00', 'Asia/Manila'));
    $host = eventAccount('Hana Host');
    $host->forceFill(['organizer_status' => 'approved', 'organizer_approved_at' => now()])->save();
    OrganizerPaymentMethod::query()->create(['user_id' => $host->id, 'type' => 'gcash', 'name' => 'GCash', 'account_name' => 'Hana Host', 'account_number' => '09170000000', 'is_active' => true]);

    // 1–2. Created without a booking, at a place CourtFlex doesn't know, with its own courts.
    $created = callAs($host, 'POST', 'open-play', [
        'organizer_type' => 'personal', 'organizer_id' => $host->id, 'title' => 'Friday Night Skill-Based Pickleball Open Play',
        'capacity' => 32, 'fee' => '150', 'member_fee' => '150', 'play_mode' => 'doubles', 'team_mode' => 'ad_hoc', 'match_format' => 'round_robin', 'is_ranked' => true,
        'starts_at' => '2026-12-04T18:00:00+08:00', 'ends_at' => '2026-12-04T22:00:00+08:00',
        'venue_mode' => 'external',
        'external_venue' => ['name' => 'San Roque Covered Court', 'address' => '12 Mabini Street', 'barangay' => 'San Roque', 'city' => 'Marikina', 'province' => 'Metro Manila'],
        'external_courts' => array_map(fn (string $name): array => ['name' => $name], array_keys(EVENT_LEVELS)),
    ])->assertCreated()->json('data');
    $session = OpenPlaySession::query()->findOrFail($created['id']);
    $url = "open-play/{$session->id}";
    $courts = array_column($created['courts'], 'id', 'name');

    expect($created['venue'])->toMatchArray(['name' => 'San Roque Covered Court', 'external' => true])
        ->and(array_keys($courts))->toBe(array_keys(EVENT_LEVELS))
        ->and($created['court_fee'])->toBe('0.00');

    callAs($host, 'PUT', "{$url}/groups", ['assignment' => 'automatic', 'groups' => array_map(
        fn (string $court, string $level): array => ['name' => ucfirst($level), 'levels' => [$level], 'court_ids' => [$courts[$court]]],
        array_keys(EVENT_LEVELS), EVENT_LEVELS,
    )])->assertOk();

    // 3–4. Thirty-two players register and pay the host directly; the host checks each payment.
    $players = collect(EVENT_LEVELS)->flatMap(fn (string $level): array => array_map(fn (int $n): User => eventAccount(ucfirst($level)." Player {$n}", $level), range(1, 8)))->shuffle(7);
    $players->each(function (User $player, int $index) use ($url, $host): void {
        $registration = callAs($player, 'POST', "{$url}/register")->assertCreated();
        $row = OpenPlayParticipant::query()->where('user_id', $player->id)->sole();
        $this->post("/api/v1/{$url}/participants/{$row->id}/receipt", ['payment_method' => 'gcash', 'reference' => "GC-{$index}-2026", 'receipt' => UploadedFile::fake()->image('paid.png', 40, 60)], ['Accept' => 'application/json'])->assertOk();

        if ($index === 0) {
            callAs($player, 'POST', "{$url}/participants/{$row->id}/payment/confirm")->assertForbidden();
        }

        callAs($host, 'POST', "{$url}/participants/{$row->id}/payment/confirm")->assertOk();
    });
    callAs($host, 'POST', "{$url}/participants/".OpenPlayParticipant::query()->value('id').'/payment/confirm')->assertConflict();

    expect(OpenPlayFeePayment::query()->where('status', 'confirmed')->count())->toBe(32)
        ->and((float) OpenPlayFeePayment::query()->where('status', 'confirmed')->sum('amount'))->toBe(4800.0);
    callAs(eventAccount('Late Player', 'beginner'), 'POST', "{$url}/register")->assertSuccessful();
    expect(OpenPlayParticipant::query()->where('status', 'waitlisted')->count())->toBe(1);

    // 6–7. Every group gets its own valid rotating-partner schedule.
    $groups = $session->groups()->orderBy('sort_order')->get();
    $previews = callAs($host, 'POST', "{$url}/schedule/preview", ['lines' => $groups->map(fn ($group): array => ['group_id' => $group->id, 'target' => 'rounds', 'amount' => 7])->all()])->assertOk()->json('data');
    callAs($host, 'PUT', "{$url}/schedule", ['lines' => array_map(fn (array $p): array => ['group_id' => $p['group_id'], 'seed' => $p['seed'], 'token' => $p['token']] + $p['settings'], $previews)])->assertOk();

    // 11. One referee per court for the whole night.
    $referees = collect(EVENT_LEVELS)->map(fn (string $level): User => eventAccount(ucfirst($level).' Referee'));
    $referees->each(fn (User $referee, string $court) => callAs($host, 'PATCH', "{$url}/courts/{$courts[$court]}/scorer", ['scoring_mode' => 'live_scorer', 'scorer_user_id' => $referee->id])->assertOk());

    // 5. The night starts and everybody checks in.
    travelTo(Carbon::parse('2026-12-04 18:00:00', 'Asia/Manila'));
    callAs($host, 'POST', "{$url}/start")->assertOk();
    $session->participants()->where('status', 'registered')->get()->each(fn (OpenPlayParticipant $p) => callAs($host, 'POST', "{$url}/participants/{$p->id}/check-in")->assertSuccessful());

    $levels = $session->participants()->with('user.playerProfile')->get()->mapWithKeys(fn (OpenPlayParticipant $p): array => [$p->id => $p->user->playerProfile->skill_level]);
    $live = onCourtNow($session);

    // 6, 8–10. Each court calls four of its own group's players; the other sixteen wait.
    expect($live)->toHaveCount(4)
        ->and($session->participants()->where('participant_state', 'waiting')->count())->toBe(16);
    foreach (EVENT_LEVELS as $court => $level) {
        expect($live[$court]->allPlayerIds())->toHaveCount(4)
            ->and($levels->only($live[$court]->allPlayerIds())->unique()->values()->all())->toBe([$level])
            // 11. The referee hears about this court's match and no other.
            ->and($live[$court]->scorer_user_id)->toBe($referees[$court]->id)
            ->and(AppNotification::query()->where('user_id', $referees[$court]->id)->where('type', 'umpire_match_ready')->get()->every(fn (AppNotification $n): bool => str_contains("{$n->title} {$n->body}", $court)))->toBeTrue()
            ->and(AppNotification::query()->where('user_id', $referees[$court]->id)->where('type', 'umpire_match_ready')->exists())->toBeTrue();
    }

    $finish = function (OpenPlayMatch $match, int $winner = 0) use ($host, $url): void {
        callAs($host, 'POST', "{$url}/matches/{$match->id}/start")->assertOk();
        callAs($host, 'POST', "{$url}/matches/{$match->id}/complete", $winner === 0 ? ['team_a_score' => 11, 'team_b_score' => 7] : ['team_a_score' => 6, 'team_b_score' => 11])->assertOk();
    };

    // 12. Court 1 plays three matches while the others still play their first.
    $others = $live->except('Court 1')->map->id->all();
    foreach (range(1, 3) as $_) {
        $finish(onCourtNow($session)['Court 1']);
    }
    expect(onCourtNow($session)->except('Court 1')->map->id->all())->toBe($others)
        ->and($session->matches()->where('status', 'completed')->count())->toBe(3);

    // 16. The same result sent twice counts once.
    $repeated = $session->matches()->where('status', 'completed')->latest('id')->first();
    $repeat = callAs($host, 'POST', "{$url}/matches/{$repeated->id}/complete", ['team_a_score' => 11, 'team_b_score' => 7]);
    expect($repeat->status())->toBeLessThan(500)
        ->and($session->participants()->sum('games_played'))->toEqual(12);

    // 17–18. The Court 2 referee loses the internet, keeps scoring, and the taps arrive later, twice.
    $second = onCourtNow($session)['Court 2'];
    callAs($host, 'POST', "{$url}/matches/{$second->id}/start")->assertOk();
    $game = $second->fresh()->gameMatch;
    $taps = array_map(fn (int $n): array => [
        'id' => "tap-{$n}", 'idempotency_key' => "tap-{$n}", 'entity_type' => 'match_score_event', 'entity_id' => (string) $game->id, 'operation' => 'CREATE', 'base_version' => 0,
        'payload' => ['match_id' => (string) $game->id, 'event_uuid' => "tap-{$n}", 'type' => 'rally', 'winner' => 1],
    ], range(1, 40));
    $referee = $referees['Court 2'];
    callAs($referees['Court 3'], 'POST', "matches/{$game->id}/score-events", ['event_uuid' => 'wrong-court', 'winner' => 0])->assertForbidden();
    $scored = collect(callAs($referee, 'POST', 'sync/push', ['device_id' => 'court-2-phone', 'operations' => $taps], 'court-2-phone')->assertOk()->json('data.results'));
    $points = $scored->where('status', 'applied')->count();
    $again = collect(callAs($referee, 'POST', 'sync/push', ['device_id' => 'court-2-phone', 'operations' => array_slice($taps, 0, $points)], 'court-2-phone')->assertOk()->json('data.results'));
    expect($points)->toBeGreaterThan(10)
        ->and($again->where('status', 'applied')->count())->toBe($points)
        ->and($game->events()->count())->toBe($points);

    $result = fn (string $key, array $payload): array => ['id' => "op-{$key}", 'idempotency_key' => $key, 'entity_type' => 'match_result', 'entity_id' => (string) $game->id, 'operation' => 'UPDATE', 'base_version' => $points, 'payload' => $payload];
    callAs($referee, 'POST', 'sync/push', ['device_id' => 'court-2-phone', 'operations' => [$result('final', [])]], 'court-2-phone')->assertJsonPath('data.results.0.status', 'applied');
    // The host records what the referee sent. Pressing it twice counts once.
    expect($second->fresh())->status->toBe(MatchLifecycleStatus::AwaitingConfirmation)->winner_side->toBe(1);
    callAs($host, 'POST', "{$url}/matches/{$second->id}/complete")->assertOk();
    callAs($host, 'POST', "{$url}/matches/{$second->id}/complete")->assertOk();
    expect($second->fresh())->status->toBe(MatchLifecycleStatus::Completed)->winner_side->toBe(1)
        ->and($session->participants()->sum('games_played'))->toEqual(16);

    // 19. A different result for the same match, from another phone, changes nothing.
    $conflict = callAs($referee, 'POST', 'sync/push', ['device_id' => 'spare-phone', 'operations' => [$result('other', ['winner_side' => 0])]], 'spare-phone')->json('data.results.0.status');
    expect($conflict)->not->toBe('applied')->and($second->fresh()->winner_side)->toBe(1);

    // 12–15. The courts finish their schedules at their own pace.
    for ($turn = 0; $turn < 40 && ($open = onCourtNow($session))->isNotEmpty(); $turn++) {
        foreach ($open as $court => $match) {
            expect($match->scorer_user_id)->toBe($referees[$court]->id)
                ->and($levels->only($match->allPlayerIds())->unique()->values()->all())->toBe([EVENT_LEVELS[$court]]);
            $finish($match, $match->id % 2);
        }
    }

    $played = $session->matches()->where('status', 'completed')->get();
    expect($played)->toHaveCount(28)
        ->and($played->groupBy('open_play_group_id')->map->count()->unique()->values()->all())->toBe([7]);

    // 13. Nobody partners the same person twice while there is someone new to play with.
    $pairs = $played->flatMap(fn (OpenPlayMatch $m): array => [$m->team_a, $m->team_b])->map(fn (array $pair): string => collect($pair)->map(fn ($id): int => (int) $id)->sort()->join('-'));
    expect($pairs->duplicates())->toBeEmpty();

    // 14. Every group's standings hold exactly its own results.
    $boards = callAs($host, 'GET', "{$url}/leaderboard?per_page=50")->assertOk()->json('data.groups');
    foreach (collect($boards)->whereNotNull('group_id') as $board) {
        expect($board['players'])->toHaveCount(8)
            ->and(array_sum(array_column($board['players'], 'wins')))->toBe(14)
            ->and(array_sum(array_column($board['players'], 'losses')))->toBe(14);
    }

    // 20–21. No playoffs were turned on, so the night ends and the results stay.
    callAs($players[0], 'POST', "{$url}/complete")->assertForbidden();
    // The night can't end until the host settles the score that disagreed.
    callAs($host, 'POST', "{$url}/complete")->assertConflict();
    $disagreement = MatchResultSubmission::query()->where('status', 'pending')->sole();
    expect($disagreement->open_play_match_id)->toBe($second->id);
    callAs($host, 'POST', "{$url}/matches/{$second->id}/submissions/{$disagreement->id}/review", ['decision' => 'reject'])->assertOk();
    callAs($host, 'POST', "{$url}/complete")->assertOk();
    $report = callAs($host, 'GET', "events/open_play/{$session->id}/report")->assertOk()->json('data');
    expect($session->fresh()->status->value)->toBe('completed')
        ->and($session->matches()->whereNotNull('team_a_playoff_id')->count())->toBe(0)
        ->and($report)->not->toBeEmpty()
        ->and($session->matches()->where('status', 'completed')->count())->toBe(28)
        ->and($second->fresh()->winner_side)->toBe(1);

    // 22. Nothing was booked, and CourtFlex took no money.
    expect(Booking::query()->count())->toBe(0)->and(Payment::query()->count())->toBe(0);
});
