<?php

use App\Models\AuditLog;
use App\Models\Court;
use App\Models\GameMatch;
use App\Models\PlayerProfile;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Tournament;
use App\Models\TournamentCategory;
use App\Models\TournamentMatch;
use App\Models\TournamentParticipant;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function divisionPlayer(string $level = 'beginner', ?string $gender = null): User
{
    $user = User::factory()->create(['account_status' => 'active', 'gender' => $gender]);
    PlayerProfile::query()->create(['user_id' => $user->id, 'display_name' => $user->name, 'skill_level' => $level]);

    return $user;
}

/** @return array<string, mixed> */
function divisionRow(string $name, array $changes = []): array
{
    return [
        'name' => $name, 'match_type' => 'singles', 'gender_rule' => 'open', 'format' => 'single_elimination',
        'capacity' => 4, 'entry_fee' => '0', ...$changes,
    ];
}

/** A tournament's divisions by name, with this many players in each. */
function fillDivisions(Tournament $tournament, array $counts): void
{
    foreach ($counts as $name => $count) {
        $division = $tournament->divisions()->where('name', $name)->sole();

        for ($i = 0; $i < $count; $i++) {
            TournamentParticipant::query()->create([
                'tournament_id' => $tournament->id,
                'tournament_category_id' => $division->id,
                'user_id' => divisionPlayer()->id,
                'status' => 'registered',
                'fee_due' => $division->entry_fee,
            ]);
        }
    }
}

/** Play every match that is ready until nothing is left, the first side always winning. */
function playOut(string $url, Tournament $tournament): void
{
    while (($slot = TournamentMatch::query()
        ->where('tournament_id', $tournament->id)
        ->whereNull('winner_id')
        ->whereNotNull('match_id')
        ->orderBy('id')
        ->first()) !== null) {
        test()->postJson("{$url}/matches/{$slot->id}/result", ['winner_id' => $slot->participant1_id, 'score' => '11-4'])->assertOk();
    }
}

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->venue = Tenant::factory()->create(['status' => 'active']);
    $this->owner = divisionPlayer();
    TenantUser::query()->create([
        'tenant_id' => $this->venue->id,
        'user_id' => $this->owner->id,
        'role_id' => Role::query()->where('name', 'owner')->sole()->id,
        'status' => 'active',
    ]);
    $this->courts = Court::factory()->count(3)->create(['tenant_id' => $this->venue->id]);
    $this->input = [
        'host' => ['type' => 'venue', 'id' => (string) $this->venue->id],
        'venue_id' => (string) $this->venue->id,
        'court_ids' => $this->courts->modelKeys(),
        'name' => 'Skills Cup',
        'game' => ['target' => 11, 'best_of' => 1, 'scoring' => 'rally'],
        'starts_at' => now()->addWeek()->toIso8601String(),
        'ends_at' => now()->addWeek()->addHours(10)->toIso8601String(),
        'registration_closes_at' => now()->addDays(5)->toIso8601String(),
        'divisions' => [divisionRow('Beginner', ['levels' => ['beginner']]), divisionRow('Advanced', ['levels' => ['advanced', 'pro'], 'capacity' => 8])],
    ];
    $this->create = function (array $changes = []): Tournament {
        $id = $this->postJson('/api/v1/tournaments', [...$this->input, ...$changes])->assertCreated()->json('data.id');
        $this->url = "/api/v1/tournaments/{$id}";

        return Tournament::query()->findOrFail($id);
    };
    $this->actingAs($this->owner, 'sanctum');
});

test('a tournament is created with divisions and court rules sent by position', function (): void {
    $tournament = ($this->create)([
        'divisions' => [
            divisionRow('Beginner', ['levels' => ['beginner'], 'entry_fee' => '300']),
            divisionRow('Mixed', ['match_type' => 'doubles', 'gender_rule' => 'mixed', 'capacity' => 6, 'format' => 'pool_knockout', 'pools' => 2, 'entry_fee' => '500']),
        ],
        'court_rules' => [
            ['court_id' => 0, 'division_ids' => [0]],
            ['court_id' => 2, 'stages' => ['finals']],
        ],
    ]);
    $divisions = $tournament->divisions()->get();

    expect($tournament)->capacity->toBe(10)->entry_fee->toBe('300.00')
        ->and($tournament->court_rules[0])->toMatchArray(['court_id' => $this->courts[0]->id, 'division_ids' => [$divisions[0]->id]])
        ->and($tournament->court_rules[1])->toMatchArray(['court_id' => $this->courts[2]->id, 'stages' => ['finals'], 'division_ids' => []]);

    $this->getJson($this->url)
        ->assertJsonPath('data.division_names', ['Beginner', 'Mixed'])
        ->assertJsonPath('data.entry_fee_max', '500.00')
        ->assertJsonPath('data.divisions.1.gender_rule', 'mixed')
        ->assertJsonCount(2, 'data.court_rules');

    // How courts are used is the organizers' business.
    $this->actingAs(divisionPlayer(), 'sanctum')->getJson($this->url)->assertJsonPath('data.court_rules', null);
});

test('divisions that make no sense are refused', function (array $rows, string $field): void {
    $this->postJson('/api/v1/tournaments', [...$this->input, 'divisions' => $rows])
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    'same name' => [fn () => [divisionRow('Open'), divisionRow('open')], 'divisions.1.name'],
    'mixed singles' => [fn () => [divisionRow('Mixed', ['gender_rule' => 'mixed'])], 'divisions.0.gender_rule'],
    'rating range upside down' => [fn () => [divisionRow('Open', ['min_rating' => 1500, 'max_rating' => 1200])], 'divisions.0.max_rating'],
    'too few entries for the pools' => [fn () => [divisionRow('Open', ['format' => 'pool_knockout', 'pools' => 4, 'capacity' => 8])], 'divisions.0.capacity'],
    'unknown level' => [fn () => [divisionRow('Open', ['levels' => ['expert']])], 'divisions.0.levels.0'],
    'cap below the target' => [fn () => [divisionRow('Open', ['game' => ['target' => 15, 'best_of' => 1, 'scoring' => 'rally', 'cap' => 12]])], 'divisions.0.game'],
]);

test('rules that leave a match without a court are refused', function (): void {
    $this->postJson('/api/v1/tournaments', [
        ...$this->input,
        'court_rules' => [
            ['court_id' => 0, 'division_ids' => [0]],
            ['court_id' => 1, 'levels' => ['beginner']],
            ['court_id' => 2, 'open' => false],
        ],
    ])->assertUnprocessable()->assertJsonValidationErrors('court_rules');

    expect(Tournament::query()->count())->toBe(0);
});

test('players enter only the divisions they qualify for', function (): void {
    $tournament = ($this->create)(['divisions' => [
        divisionRow('Beginner', ['levels' => ['beginner']]),
        divisionRow('Women', ['gender_rule' => 'women']),
        divisionRow('Rated', ['min_rating' => 1400]),
        divisionRow('Mixed', ['match_type' => 'doubles', 'gender_rule' => 'mixed']),
    ]]);
    [$beginner, $women, $rated, $mixed] = $tournament->divisions()->pluck('id')->all();
    $man = divisionPlayer('advanced', 'male');
    $enter = fn (int $division, array $more = []) => $this->postJson("{$this->url}/register", ['division_id' => $division, ...$more]);

    $this->actingAs($man, 'sanctum');
    $this->postJson("{$this->url}/register")->assertUnprocessable()->assertJsonValidationErrors('division_id');
    $enter($beginner)->assertUnprocessable()->assertJsonValidationErrors('division_id');
    $enter($women)->assertUnprocessable()->assertJsonValidationErrors('division_id');
    $enter($rated)->assertUnprocessable()->assertJsonValidationErrors('division_id');
    $enter($mixed, ['partner_id' => divisionPlayer('advanced', 'male')->id])->assertUnprocessable()->assertJsonValidationErrors('partner_id');
    $enter($mixed, ['partner_id' => divisionPlayer('advanced', 'female')->id])->assertCreated();

    expect(TournamentParticipant::query()->sole()->tournament_category_id)->toBe($mixed);
    $this->getJson($this->url)->assertJsonPath('data.divisions.3.entries_count', 1);
});

test('one full division does not close the others', function (): void {
    $tournament = ($this->create)(['divisions' => [divisionRow('One'), divisionRow('Two')]]);
    fillDivisions($tournament, ['One' => 4]);
    [$one, $two] = $tournament->divisions()->pluck('id')->all();

    $this->actingAs(divisionPlayer(), 'sanctum');
    $this->postJson("{$this->url}/register", ['division_id' => $one])->assertUnprocessable();
    $this->postJson("{$this->url}/register", ['division_id' => $two])->assertCreated();
});

test('the old registration address does not skip the division checks', function (): void {
    ($this->create)();

    $this->actingAs(divisionPlayer(), 'sanctum')->postJson(str_replace('/api/v1', '/api/v1/players', $this->url).'/register')->assertStatus(409);
});

test('each division has its own draw and champion, and the last one ends the tournament', function (): void {
    $tournament = ($this->create)(['divisions' => [
        divisionRow('Knockout'),
        divisionRow('League', ['format' => 'round_robin', 'game' => ['target' => 15, 'best_of' => 1, 'scoring' => 'rally', 'cap' => 17]]),
    ]]);
    fillDivisions($tournament, ['Knockout' => 4, 'League' => 3]);
    $data = $this->postJson("{$this->url}/start")->assertOk()->json('data');
    [$knockout, $league] = $tournament->divisions()->get()->all();

    expect(collect($data['matches'])->countBy('division_id')->all())->toBe([(string) $knockout->id => 3, (string) $league->id => 3])
        ->and($data['standings'])->toHaveCount(1)
        ->and($data['standings'][0]['division_id'])->toBe((string) $league->id)
        ->and(TournamentParticipant::query()->where('seed', 1)->count())->toBe(2)
        ->and(TournamentMatch::query()->where('tournament_category_id', $league->id)->first()->game->format)->toMatchArray(['target' => 15, 'cap' => 17]);

    foreach (TournamentMatch::query()->where('tournament_category_id', $league->id)->get() as $slot) {
        $this->postJson("{$this->url}/matches/{$slot->id}/result", ['winner_id' => $slot->participant1_id, 'score' => '15-4'])->assertOk();
    }

    expect($league->fresh())->status->toBe('completed')->champion_participant_id->not->toBeNull()
        ->and($tournament->fresh()->status)->toBe('in_progress');

    playOut($this->url, $tournament);

    expect($tournament->fresh())->status->toBe('completed')->champion_participant_id->toBeNull();
    $this->getJson($this->url)
        ->assertJsonPath('data.divisions.0.podium.0.label', 'Champion')
        ->assertJsonPath('data.divisions.1.podium.0.label', 'Champion')
        ->assertJsonPath('data.podium', []);
    $this->getJson("/api/v1/public/tournaments/{$tournament->id}/results")->assertJsonCount(2, 'data.divisions');
    $this->getJson("/api/v1/public/tournaments/{$tournament->slug}/bracket")
        ->assertJsonPath('data.divisions.1.name', 'League')
        ->assertJsonPath('data.divisions.0.podium.0.position', 1);
});

test('a division that is too small stops the start until it is cancelled', function (): void {
    $tournament = ($this->create)(['divisions' => [divisionRow('Big'), divisionRow('Small')]]);
    fillDivisions($tournament, ['Big' => 4, 'Small' => 1]);
    $small = $tournament->divisions()->where('name', 'Small')->sole();
    $this->postJson("{$this->url}/start")->assertConflict()->assertJsonFragment(['message' => 'Small needs at least 2 entries to start; it has 1. Move them to another division, or cancel this one.']);

    $this->postJson("{$this->url}/divisions/{$small->id}/cancel", ['reason' => 'too few'])->assertUnprocessable();
    $this->postJson("{$this->url}/divisions/{$small->id}/cancel", ['reason' => 'Not enough players entered.'])->assertOk()->assertJsonPath('data.capacity', 4);

    expect($small->participants()->sole()->status)->toBe('withdrawn');
    $this->postJson("{$this->url}/start")->assertOk();
    playOut($this->url, $tournament);

    // The one division that was played decides the tournament's champion.
    expect($tournament->fresh())->status->toBe('completed')->champion_participant_id->not->toBeNull();
});

test('an entry moves to another division, and accepting an ineligible player is recorded', function (): void {
    $tournament = ($this->create)(['divisions' => [divisionRow('Beginner'), divisionRow('Pro', ['levels' => ['pro']]), divisionRow('Paid', ['entry_fee' => '200'])]]);
    fillDivisions($tournament, ['Beginner' => 1]);
    [, $pro, $paid] = $tournament->divisions()->pluck('id')->all();
    $entry = TournamentParticipant::query()->sole();
    $move = fn (array $data) => $this->postJson("{$this->url}/entries/{$entry->id}/division", $data);

    $move(['division_id' => $paid])->assertConflict();
    $move(['division_id' => $pro])->assertUnprocessable()->assertJsonValidationErrors('division_id');
    $move(['division_id' => $pro, 'allow_ineligible' => true])->assertOk();

    expect($entry->fresh()->tournament_category_id)->toBe($pro)
        ->and(AuditLog::query()->where('action', 'tournament.entry.moved')->sole()->new_values['allowed_ineligible'])->toContain('Pro');
});

test('editing divisions keeps the ones with entries', function (): void {
    $tournament = ($this->create)(['divisions' => [divisionRow('One'), divisionRow('Two')]]);
    fillDivisions($tournament, ['One' => 2]);
    [$one, $two] = $tournament->divisions()->pluck('id')->all();

    $this->patchJson($this->url, ['divisions' => [divisionRow('Two', ['id' => $two])]])->assertUnprocessable()->assertJsonValidationErrors('divisions');
    $this->patchJson($this->url, ['divisions' => [divisionRow('One', ['id' => $one, 'match_type' => 'doubles'])]])->assertUnprocessable()->assertJsonValidationErrors('divisions.0.match_type');
    $this->patchJson($this->url, ['divisions' => [divisionRow('First', ['id' => $one, 'capacity' => 16]), divisionRow('Three')]])->assertOk()->assertJsonPath('data.capacity', 20);

    expect($tournament->divisions()->pluck('name')->all())->toBe(['First', 'Three'])
        ->and(TournamentCategory::query()->find($two))->toBeNull();

    // A change to the name alone leaves them as they are.
    $this->patchJson($this->url, ['name' => 'Skills Cup 2'])->assertOk()->assertJsonPath('data.capacity', 20);
});

test('matches go to the courts their division and stage are kept for', function (): void {
    $tournament = ($this->create)([
        'divisions' => [divisionRow('Beginner'), divisionRow('Advanced')],
        'court_rules' => [
            ['court_id' => 0, 'division_ids' => [0]],
            ['court_id' => 1, 'division_ids' => [1]],
            ['court_id' => 2, 'stages' => ['finals']],
        ],
    ]);
    fillDivisions($tournament, ['Beginner' => 4, 'Advanced' => 4]);
    $this->postJson("{$this->url}/start")->assertOk();
    playOut($this->url, $tournament);
    [$beginner, $advanced] = $tournament->divisions()->pluck('id')->all();
    $courtsOf = fn (int $division, int $round): array => TournamentMatch::query()
        ->where(['tournament_category_id' => $division, 'round_number' => $round])->pluck('court_id')->unique()->values()->all();

    expect($courtsOf($beginner, 1))->toBe([$this->courts[0]->id])
        ->and($courtsOf($advanced, 1))->toBe([$this->courts[1]->id])
        ->and($courtsOf($beginner, 2))->toBe([$this->courts[2]->id])
        ->and($courtsOf($advanced, 2))->toBe([$this->courts[2]->id]);
});

test('closing a court during play moves only the matches still waiting', function (): void {
    $tournament = ($this->create)(['divisions' => [divisionRow('Open', ['capacity' => 8])]]);
    fillDivisions($tournament, ['Open' => 8]);
    $this->postJson("{$this->url}/start")->assertOk();
    [$started, $waiting] = [
        GameMatch::query()->where('court_id', $this->courts[0]->id)->orderBy('id')->first(),
        GameMatch::query()->where('court_id', $this->courts[0]->id)->orderByDesc('id')->first(),
    ];
    $started->update(['status' => 'in_progress']);

    $this->putJson("{$this->url}/court-rules", ['court_rules' => [['court_id' => $this->courts[0]->id, 'open' => false]]])->assertOk();

    expect($started->fresh()->court_id)->toBe($this->courts[0]->id)
        ->and($waiting->fresh()->court_id)->not->toBe($this->courts[0]->id)
        ->and(TournamentMatch::query()->where('match_id', $waiting->id)->sole()->court_id)->toBe($waiting->fresh()->court_id);

    $all = $this->courts->map(fn (Court $court): array => ['court_id' => $court->id, 'open' => false])->all();
    $this->putJson("{$this->url}/court-rules", ['court_rules' => $all])->assertUnprocessable()->assertJsonValidationErrors('court_rules');
});

test('a match moves to a court kept for others only when the organizer insists', function (): void {
    $tournament = ($this->create)([
        'divisions' => [divisionRow('Open')],
        'court_rules' => [['court_id' => 2, 'stages' => ['finals']]],
    ]);
    fillDivisions($tournament, ['Open' => 4]);
    $this->postJson("{$this->url}/start")->assertOk();
    $slot = TournamentMatch::query()->whereNotNull('match_id')->first();
    $move = fn (array $data) => $this->patchJson("{$this->url}/matches/{$slot->id}/court", $data);

    $move(['court_id' => $this->courts[2]->id])->assertUnprocessable()->assertJsonValidationErrors('court_id');
    $move(['court_id' => $this->courts[2]->id, 'ignore_rules' => true])->assertOk();
    expect($slot->fresh()->court_id)->toBe($this->courts[2]->id)->and($slot->game->fresh()->court_id)->toBe($this->courts[2]->id);

    $slot->game->update(['status' => 'in_progress']);
    $move(['court_id' => $this->courts[1]->id])->assertConflict();
    $move(['court_id' => Court::factory()->create()->id, 'ignore_rules' => true])->assertConflict();
});

test('only organizers change divisions and courts', function (): void {
    $tournament = ($this->create)();
    fillDivisions($tournament, ['Beginner' => 1]);
    $division = $tournament->divisions()->first();
    $entry = TournamentParticipant::query()->sole();
    $stranger = divisionPlayer();
    $stranger->tenantUsers()->create([
        'tenant_id' => Tenant::factory()->create()->id,
        'role_id' => Role::query()->where('name', 'organizer')->sole()->id,
        'status' => 'active',
    ]);
    $this->actingAs($stranger, 'sanctum');

    $this->postJson("{$this->url}/divisions/{$division->id}/cancel", ['reason' => 'Because I want to.'])->assertForbidden();
    $this->postJson("{$this->url}/entries/{$entry->id}/division", ['division_id' => $division->id])->assertForbidden();
    $this->putJson("{$this->url}/court-rules", ['court_rules' => []])->assertForbidden();
    $this->patchJson("{$this->url}/matches/1/court", ['court_id' => $this->courts[0]->id])->assertForbidden();
});
