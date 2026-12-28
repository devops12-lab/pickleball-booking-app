<?php

use App\Models\AppNotification;
use App\Models\Court;
use App\Models\GameMatch;
use App\Models\OpenPlayGroup;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\PlayerProfile;
use App\Models\PlayerStatistic;
use App\Models\User;
use App\Services\OpenPlay\AutoPlanner;
use App\Services\OpenPlay\ParticipantManager;
use App\Services\OpenPlay\QueueManager;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->host = groupPlayer('intermediate');
    $this->session = OpenPlaySession::factory()->inProgress()->create([
        'host_id' => $this->host->id,
        'organizer_type' => 'personal',
        'organizer_id' => $this->host->id,
        'play_mode' => 'doubles',
        'match_format' => 'fair_queue',
        'max_participants' => 60,
    ]);
    $this->courts = Court::factory()->count(3)->create(['tenant_id' => $this->session->tenant_id]);
    $this->session->update(['court_id' => $this->courts[0]->id]);
    $this->session->courts()->sync($this->courts->modelKeys());
    $this->actingAs($this->host, 'sanctum');
});

function groupPlayer(?string $level): User
{
    $user = User::factory()->create();
    PlayerProfile::query()->updateOrCreate(['user_id' => $user->id], ['display_name' => $user->name, 'skill_level' => $level ?? 'beginner']);

    if ($level === null) {
        PlayerProfile::query()->where('user_id', $user->id)->delete();
    }

    return $user;
}

/** @return list<OpenPlayParticipant> */
function waitingPlayers(OpenPlaySession $session, int $count, ?string $level): array
{
    return array_map(fn (): OpenPlayParticipant => OpenPlayParticipant::factory()->waiting()->create([
        'open_play_session_id' => $session->id,
        'user_id' => groupPlayer($level)->id,
    ]), range(1, $count));
}

/** Beginner on court 1, advanced on courts 2 and 3. */
function twoGroups($courts, array $settings = [], array $beginner = [], array $advanced = []): array
{
    return $settings + [
        'assignment' => 'automatic',
        'groups' => [
            $beginner + ['name' => 'Beginner', 'levels' => ['beginner', 'novice'], 'court_ids' => [$courts[0]->id]],
            $advanced + ['name' => 'Advanced', 'levels' => ['advanced', 'pro'], 'court_ids' => [$courts[1]->id, $courts[2]->id]],
        ],
    ];
}

function groupsUrl(string $path = 'groups'): string
{
    return '/api/v1/open-play/'.test()->session->id.'/'.$path;
}

function groupNamed(string $name): OpenPlayGroup
{
    return OpenPlayGroup::query()->where('name', $name)->sole();
}

test('each group fills its own courts with its own players', function (): void {
    waitingPlayers($this->session, 9, 'beginner');
    waitingPlayers($this->session, 8, 'advanced');

    $this->putJson(groupsUrl(), twoGroups($this->courts))->assertOk()->assertJsonPath('data.skill_groups.groups.0.player_count', 9);

    $matches = OpenPlayMatch::query()->where('open_play_session_id', $this->session->id)->get();
    expect($matches)->toHaveCount(3);

    foreach ($matches as $match) {
        $levels = OpenPlayParticipant::query()->whereIn('id', $match->allPlayerIds())->with('user.playerProfile')->get()
            ->pluck('user.playerProfile.skill_level')->unique()->all();
        $isBeginner = (int) $match->open_play_group_id === groupNamed('Beginner')->id;

        expect($levels)->toBe([$isBeginner ? 'beginner' : 'advanced'])
            ->and((int) $match->court_id === $this->courts[0]->id)->toBe($isBeginner);
    }
});

test('groups move on independently and never mix over many rounds', function (): void {
    waitingPlayers($this->session, 6, 'novice');
    waitingPlayers($this->session, 10, 'pro');
    $this->putJson(groupsUrl(), twoGroups($this->courts))->assertOk();
    $groupOf = $this->session->participants()->pluck('open_play_group_id', 'id');

    for ($i = 0; $i < 24; $i++) {
        // Always finish the newest beginner match, so its court runs ahead of the others.
        $match = OpenPlayMatch::query()->where('open_play_session_id', $this->session->id)->where('status', 'called')
            ->orderByRaw('open_play_group_id = ? desc', [$i % 3 === 0 ? groupNamed('Advanced')->id : groupNamed('Beginner')->id])
            ->orderBy('id')->firstOrFail();
        $this->postJson(groupsUrl("matches/{$match->id}/start"))->assertOk();
        $this->postJson(groupsUrl("matches/{$match->id}/complete"), ['winner_side' => 0, 'team_a_score' => 11, 'team_b_score' => 5])->assertOk();

        expect(OpenPlayMatch::query()->where('open_play_session_id', $this->session->id)->where('status', 'called')->count())->toBe(3);
    }

    OpenPlayMatch::query()->where('open_play_session_id', $this->session->id)->get()->each(
        fn (OpenPlayMatch $match) => expect(collect($match->allPlayerIds())->map(fn ($id) => (int) $groupOf[$id])->unique()->all())
            ->toBe([(int) $match->open_play_group_id]),
    );
});

test('a player who fits nowhere stays out and the host is told once', function (): void {
    [$odd] = waitingPlayers($this->session, 1, 'intermediate');
    waitingPlayers($this->session, 3, 'beginner');

    $this->putJson(groupsUrl(), twoGroups($this->courts))->assertOk();
    app(AutoPlanner::class)->plan($this->session->fresh());

    expect($odd->fresh()->open_play_group_id)->toBeNull()
        ->and(OpenPlayMatch::query()->count())->toBe(0)
        ->and(AppNotification::query()->where('user_id', $this->host->id)->where('type', 'open_play_ungrouped')->count())->toBe(1);

    $board = $this->getJson(groupsUrl('dashboard'))->assertOk();
    expect(collect($board->json('data.queue.participants'))->firstWhere('participant_id', (string) $odd->id))
        ->toMatchArray(['position' => 0, 'group_id' => null, 'state' => 'waiting'])
        ->and($board->json('data.groups.0.short_by'))->toBe(1);
});

test('hybrid suggests and waits for the host', function (): void {
    [$player] = waitingPlayers($this->session, 1, 'advanced');

    $detail = $this->putJson(groupsUrl(), twoGroups($this->courts, ['assignment' => 'hybrid']))->assertOk();

    expect($player->fresh()->open_play_group_id)->toBeNull()
        ->and($detail->json('data.participants.0.suggested_group_id'))->toBe((string) groupNamed('Advanced')->id);

    $this->postJson(groupsUrl('groups/place'))->assertOk();
    expect($player->fresh()->open_play_group_id)->toBe(groupNamed('Advanced')->id);
});

test('manual leaves every player to the host', function (): void {
    [$player] = waitingPlayers($this->session, 1, 'advanced');
    $this->putJson(groupsUrl(), twoGroups($this->courts, ['assignment' => 'manual']))->assertOk();
    app(AutoPlanner::class)->plan($this->session->fresh());

    expect($player->fresh()->open_play_group_id)->toBeNull();
});

test('placing a player where they do not fit needs a reason and is logged', function (): void {
    [$player] = waitingPlayers($this->session, 1, 'advanced');
    $this->putJson(groupsUrl(), twoGroups($this->courts))->assertOk();
    $beginner = groupNamed('Beginner')->id;

    $this->putJson(groupsUrl("participants/{$player->id}/group"), ['group_id' => $beginner])->assertUnprocessable()->assertJsonValidationErrors('reason');
    expect($player->fresh()->open_play_group_id)->toBe(groupNamed('Advanced')->id);

    $this->putJson(groupsUrl("participants/{$player->id}/group"), ['group_id' => $beginner, 'reason' => 'Coaching her son'])->assertOk();
    expect($player->fresh()->open_play_group_id)->toBe($beginner);
    $this->assertDatabaseHas('audit_logs', ['action' => 'open_play.participant.grouped', 'user_id' => $this->host->id]);
});

test('a level set for the session regroups the player and leaves the profile alone', function (): void {
    [$player] = waitingPlayers($this->session, 1, 'beginner');
    $this->putJson(groupsUrl(), twoGroups($this->courts))->assertOk();

    $this->putJson(groupsUrl("participants/{$player->id}/group"), ['level' => 'advanced'])->assertOk();

    expect($player->fresh()->open_play_group_id)->toBe(groupNamed('Advanced')->id)
        ->and(PlayerProfile::query()->find($player->user_id)->skill_level)->toBe('beginner');
});

test('a player in a match cannot change groups', function (): void {
    $players = waitingPlayers($this->session, 4, 'beginner');
    $this->putJson(groupsUrl(), twoGroups($this->courts))->assertOk();

    $this->putJson(groupsUrl("participants/{$players[0]->id}/group"), ['group_id' => groupNamed('Advanced')->id, 'reason' => 'Strong'])->assertConflict();
    expect($players[0]->fresh()->open_play_group_id)->toBe(groupNamed('Beginner')->id);
});

test('a full group and a rating range keep players out', function (): void {
    $players = waitingPlayers($this->session, 3, 'beginner');
    $this->putJson(groupsUrl(), twoGroups($this->courts, [], ['max_players' => 2]))->assertOk();
    expect($this->session->participants()->where('open_play_group_id', groupNamed('Beginner')->id)->count())->toBe(2);

    // No rated match yet, so a starting rating doesn't count.
    PlayerStatistic::query()->updateOrCreate(['user_id' => $players[0]->user_id], ['doubles_rating' => 1500, 'doubles_matches' => 0]);
    PlayerStatistic::query()->updateOrCreate(['user_id' => $players[1]->user_id], ['doubles_rating' => 1500, 'doubles_matches' => 5]);
    $this->putJson(groupsUrl(), twoGroups($this->courts, [], ['id' => groupNamed('Beginner')->id, 'min_rating' => 1400]))->assertOk();

    expect($this->session->participants()->whereNotNull('open_play_group_id')->pluck('id')->all())->toBe([$players[1]->id]);
});

test('hand-made matches mix groups only when the host allows it', function (): void {
    $ids = [...waitingPlayers($this->session, 2, 'beginner'), ...waitingPlayers($this->session, 2, 'advanced')];
    $ids = array_map(fn (OpenPlayParticipant $p): int => $p->id, $ids);
    $this->putJson(groupsUrl(), twoGroups($this->courts))->assertOk();

    $this->postJson(groupsUrl('manual-match'), ['court_id' => $this->courts[0]->id, 'participant_ids' => $ids])->assertUnprocessable();
    expect(OpenPlayMatch::query()->count())->toBe(0);

    $this->putJson(groupsUrl(), ['allow_mixed' => true] + twoGroups($this->courts, [], ['id' => groupNamed('Beginner')->id], ['id' => groupNamed('Advanced')->id]))->assertOk();
    $this->postJson(groupsUrl('manual-match'), ['court_id' => $this->courts[0]->id, 'participant_ids' => $ids])->assertCreated();
    expect(OpenPlayMatch::query()->sole()->open_play_group_id)->toBeNull();
});

test("a group's match can't take another group's court", function (): void {
    $ids = array_map(fn (OpenPlayParticipant $p): int => $p->id, waitingPlayers($this->session, 4, 'beginner'));
    $this->putJson(groupsUrl(), twoGroups($this->courts, [], ['auto_match' => false]))->assertOk();
    expect(OpenPlayMatch::query()->count())->toBe(0);

    $this->postJson(groupsUrl('manual-match'), ['court_id' => $this->courts[1]->id, 'participant_ids' => $ids])->assertUnprocessable();

    // Without a court it waits, and calling it picks the group's own court.
    $match = $this->postJson(groupsUrl('manual-match'), ['participant_ids' => $ids])->assertCreated()->json('data.match_id');
    $this->postJson(groupsUrl("matches/{$match}/call"))->assertOk();
    expect((int) OpenPlayMatch::query()->find($match)->court_id)->toBe($this->courts[0]->id);
});

test('courts belong to one group and to this session', function (): void {
    $other = Court::factory()->create();

    $this->putJson(groupsUrl(), twoGroups($this->courts, [], ['court_ids' => [$this->courts[1]->id]]))->assertUnprocessable()->assertJsonValidationErrors('groups.1.court_ids');
    $this->putJson(groupsUrl(), twoGroups($this->courts, [], ['court_ids' => [$other->id]]))->assertUnprocessable()->assertJsonValidationErrors('groups.0.court_ids');
    expect(OpenPlayGroup::query()->count())->toBe(0);
});

test('a group with a match cannot be removed, and removing all goes back to one queue', function (): void {
    waitingPlayers($this->session, 4, 'beginner');
    waitingPlayers($this->session, 2, 'advanced');
    $this->putJson(groupsUrl(), twoGroups($this->courts))->assertOk();

    $this->putJson(groupsUrl(), ['groups' => []])->assertConflict();

    $match = OpenPlayMatch::query()->sole();
    $this->patchJson("/api/v1/open-play/{$this->session->id}/automation", ['automation_mode' => 'manual'])->assertOk();
    $this->postJson(groupsUrl("matches/{$match->id}/cancel"))->assertOk();
    $this->putJson(groupsUrl(), ['groups' => []])->assertOk()->assertJsonPath('data.skill_groups.groups', []);

    expect(app(QueueManager::class)->rankQueue($this->session->fresh()))->toHaveCount(6);
});

test('a group plays to its own score', function (): void {
    waitingPlayers($this->session, 4, 'beginner');
    $this->putJson(groupsUrl(), twoGroups($this->courts, [], ['target_score' => 15, 'win_by' => 1]))->assertOk();
    $this->postJson(groupsUrl('matches/'.OpenPlayMatch::query()->sole()->id.'/start'))->assertOk();

    expect(GameMatch::query()->sole()->format)->toMatchArray(['target' => 15, 'win_by' => 1]);
});

test('a player picks a group they fit when registering, and only that', function (): void {
    $this->session->update(['status' => 'published', 'starts_at' => now()->addDay(), 'ends_at' => now()->addDay()->addHours(2), 'registration_deadline' => null, 'venue_mode' => 'external']);
    $data = twoGroups($this->courts);
    $data['groups'][] = ['name' => 'Everyone', 'levels' => [], 'court_ids' => [$this->courts[2]->id]];
    $data['groups'][1]['court_ids'] = [$this->courts[1]->id];
    $this->putJson(groupsUrl(), $data)->assertOk();
    $player = groupPlayer('beginner');
    $this->actingAs($player, 'sanctum');

    $this->getJson(groupsUrl(''))->assertOk()->assertJsonPath('data.skill_groups.my_options', [(string) groupNamed('Beginner')->id, (string) groupNamed('Everyone')->id]);
    $this->postJson(groupsUrl('register'), ['preferred_group_id' => groupNamed('Advanced')->id])->assertUnprocessable();
    $this->postJson(groupsUrl('register'), ['preferred_group_id' => groupNamed('Everyone')->id])->assertCreated()
        ->assertJsonPath('data.skill_groups.my_group_id', (string) groupNamed('Everyone')->id);
});

test('only the host can change groups or move players', function (): void {
    [$player] = waitingPlayers($this->session, 1, 'beginner');
    $this->actingAs(groupPlayer('pro'), 'sanctum');

    $this->putJson(groupsUrl(), twoGroups($this->courts))->assertForbidden();
    $this->postJson(groupsUrl('groups/place'))->assertForbidden();
    $this->putJson(groupsUrl("participants/{$player->id}/group"), ['level' => 'pro'])->assertForbidden();
});

test('someone promoted from the waitlist is placed too', function (): void {
    $this->putJson(groupsUrl(), twoGroups($this->courts))->assertOk();
    $waiting = OpenPlayParticipant::factory()->create([
        'open_play_session_id' => $this->session->id, 'user_id' => groupPlayer('pro')->id,
        'status' => 'waitlisted', 'participant_state' => 'waitlisted', 'waitlist_position' => 1,
    ]);

    app(ParticipantManager::class)->promoteFromWaitlist($this->session->fresh());

    expect($waiting->fresh()->open_play_group_id)->toBe(groupNamed('Advanced')->id);
});

test('groups can share a level, and the closest one is chosen first', function (): void {
    [$player, $next] = waitingPlayers($this->session, 2, 'advanced');
    $data = twoGroups($this->courts, [], ['name' => 'Mixed', 'levels' => ['intermediate', 'advanced']], ['levels' => ['advanced'], 'max_players' => 2]);
    $this->putJson(groupsUrl(), $data)->assertOk();
    expect($player->fresh()->open_play_group_id)->toBe(groupNamed('Advanced')->id);

    // Once it's full, the next one goes to the other group that fits.
    [$third] = waitingPlayers($this->session, 1, 'advanced');
    app(AutoPlanner::class)->plan($this->session->fresh());
    expect($next->fresh()->open_play_group_id)->toBe(groupNamed('Advanced')->id)
        ->and($third->fresh()->open_play_group_id)->toBe(groupNamed('Mixed')->id);
});

test('matches planned before the groups are redrawn, and the ones already called finish', function (string $mode): void {
    $this->session->update(['automation_mode' => 'full_auto']);
    waitingPlayers($this->session, 2, 'beginner');
    waitingPlayers($this->session, 2, 'advanced');
    $this->session->courts()->sync([$this->courts[0]->id, $this->courts[1]->id]);
    app(AutoPlanner::class)->plan($this->session->fresh());
    $called = OpenPlayMatch::query()->sole();
    expect($called->status->value)->toBe('called');

    // Four more, two of each level, planned together while there is one line.
    $next = [...waitingPlayers($this->session, 2, 'beginner'), ...waitingPlayers($this->session, 2, 'advanced')];
    if ($mode === 'proposed') {
        $this->session->update(['automation_mode' => 'semi_auto']);
        app(AutoPlanner::class)->plan($this->session->fresh());
    } else {
        $this->postJson(groupsUrl('manual-match'), ['participant_ids' => array_map(fn ($p) => $p->id, $next)])->assertCreated();
    }
    $planned = OpenPlayMatch::query()->whereKeyNot($called->id)->sole();
    expect($planned->status->value)->toBe($mode);

    $data = twoGroups($this->courts);
    $data['groups'][1]['court_ids'] = [$this->courts[1]->id];
    $this->putJson(groupsUrl(), $data)->assertOk();

    expect($called->fresh()->status->value)->toBe('called')
        ->and($planned->fresh()->status->value)->toBeIn(['cancelled', 'voided'])
        ->and(OpenPlayMatch::query()->whereKeyNot([$called->id, $planned->id])->count())->toBe(0)
        ->and(collect($next)->map(fn ($p) => $p->fresh()->participant_state->value)->unique()->all())->toBe(['waiting']);
})->with(['generated', 'proposed']);
