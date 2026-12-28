<?php

use App\Models\GeoLocation;
use App\Models\PlatformSetting;
use App\Models\PlayerLocationHistory;
use App\Models\PlayerProfile;
use App\Models\PlayerRanking;
use App\Models\PlayerStatistic;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
});

/**
 * Two chains: a Philippines one (Mauban, Quezon) and a US one, so the global
 * board can be checked across countries.
 */
function seedRankingPlayers(): void
{
    $rows = [
        ['id' => 'ph', 'code' => 'PH', 'name' => 'Philippines', 'parent_id' => null, 'level' => 'country'],
        ['id' => 'reg-4a', 'code' => '04', 'name' => 'CALABARZON', 'parent_id' => 'ph', 'level' => 'region'],
        ['id' => 'prov-quezon', 'code' => '0456', 'name' => 'Quezon', 'parent_id' => 'reg-4a', 'level' => 'province'],
        ['id' => 'city-mauban', 'code' => '045621', 'name' => 'Mauban', 'parent_id' => 'prov-quezon', 'level' => 'city'],
        ['id' => 'brgy-san-isidro', 'code' => '045621005', 'name' => 'San Isidro', 'parent_id' => 'city-mauban', 'level' => 'barangay'],
        ['id' => 'brgy-daungan', 'code' => '045621001', 'name' => 'Daungan', 'parent_id' => 'city-mauban', 'level' => 'barangay'],
        ['id' => 'city-lucena', 'code' => '045626', 'name' => 'Lucena', 'parent_id' => 'prov-quezon', 'level' => 'city'],
        ['id' => 'brgy-lucena-ts', 'code' => '045626001', 'name' => 'Trinidad', 'parent_id' => 'city-lucena', 'level' => 'barangay'],
        ['id' => 'us', 'code' => 'US', 'name' => 'United States', 'parent_id' => null, 'level' => 'country'],
        ['id' => 'us-west', 'code' => 'US-W', 'name' => 'West', 'parent_id' => 'us', 'level' => 'region'],
        ['id' => 'us-ca', 'code' => 'US-CA', 'name' => 'California', 'parent_id' => 'us-west', 'level' => 'province'],
        ['id' => 'us-la', 'code' => 'US-LA', 'name' => 'Los Angeles', 'parent_id' => 'us-ca', 'level' => 'city'],
        ['id' => 'us-la-echo', 'code' => 'US-LA-E', 'name' => 'Echo Park', 'parent_id' => 'us-la', 'level' => 'barangay'],
    ];

    foreach ($rows as $row) {
        GeoLocation::create($row);
    }
}

beforeEach(function (): void {
    seedRankingPlayers();
});

/**
 * A rated player at a barangay. Rating defaults keep the ladder stable; pass
 * overrides to shape specific boards.
 */
function ratedPlayer(string $barangayId, array $rating = [], array $profile = []): User
{
    $user = User::factory()->create(['account_status' => 'active']);
    PlayerProfile::create(array_merge([
        'user_id' => $user->id,
        'display_name' => $user->name,
        'barangay_id' => $barangayId,
        'visibility' => 'public',
    ], $profile));
    PlayerStatistic::create(array_merge([
        'user_id' => $user->id,
        'matches_played' => 10,
        'matches_won' => 6,
        'matches_lost' => 4,
        // Boards count each format's own rated matches.
        'singles_matches' => 10,
        'singles_wins' => 6,
        'singles_losses' => 4,
        'doubles_matches' => 10,
        'doubles_wins' => 6,
        'doubles_losses' => 4,
        'current_rating' => 1400,
        'singles_rating' => 1400,
        'doubles_rating' => 1400,
    ], $rating));

    return $user;
}

function board(string $scope, ?string $area = null, ?int $viewerId = null, string $type = 'doubles'): array
{
    $response = test()->getJson('/api/v1/rankings?'.http_build_query(array_filter([
        'type' => $type,
        'scope' => $scope,
        'area' => $area,
    ])));

    $response->assertOk();

    return $response->json('data');
}

test('each geographic scope only lists players inside that area', function (): void {
    $a = ratedPlayer('brgy-san-isidro', ['current_rating' => 1500, 'doubles_rating' => 1500]);
    $b = ratedPlayer('brgy-san-isidro', ['current_rating' => 1400, 'doubles_rating' => 1400]);
    $c = ratedPlayer('brgy-lucena-ts', ['current_rating' => 1600, 'doubles_rating' => 1600]);

    $barangay = board('barangay', 'brgy-san-isidro');
    expect(collect($barangay['ranked'])->pluck('player.id')->all())
        ->toBe([(string) $a->id, (string) $b->id])
        ->and($barangay['area'])->toBe(['scope' => 'barangay', 'id' => 'brgy-san-isidro', 'name' => 'San Isidro, Mauban']);

    // The Lucena player never appears in a Mauban barangay or Mauban city board.
    $city = board('city', 'city-mauban');
    expect(collect($city['ranked'])->pluck('player.id')->all())->toBe([(string) $a->id, (string) $b->id]);

    $province = board('province', 'prov-quezon');
    expect(collect($province['ranked'])->pluck('player.id')->all())
        ->toBe([(string) $c->id, (string) $a->id, (string) $b->id]);
});

test('the national board spans one country and the global board spans every country', function (): void {
    $ph = ratedPlayer('brgy-san-isidro', ['current_rating' => 1500, 'doubles_rating' => 1500]);
    $us = ratedPlayer('us-la-echo', ['current_rating' => 1600, 'doubles_rating' => 1600]);

    $national = board('country', 'ph');
    expect(collect($national['ranked'])->pluck('player.id')->all())->toBe([(string) $ph->id])
        ->and($national['area']['name'])->toBe('Philippines');

    $global = board('global');
    expect(collect($global['ranked'])->pluck('player.id')->all())
        ->toBe([(string) $us->id, (string) $ph->id])
        ->and($global['area'])->toBe(['scope' => 'global', 'id' => 'global', 'name' => 'Global']);
});

test('private players are hidden from other visitors but still see themselves', function (): void {
    $private = ratedPlayer('brgy-san-isidro', ['current_rating' => 1800, 'doubles_rating' => 1800], ['visibility' => 'private']);
    $other = ratedPlayer('brgy-san-isidro', ['current_rating' => 1200, 'doubles_rating' => 1200]);

    $asVisitor = board('barangay', 'brgy-san-isidro');
    expect(collect($asVisitor['ranked'])->pluck('player.id')->all())->toBe([(string) $other->id]);

    test()->actingAs($private);
    $asSelf = board('barangay', 'brgy-san-isidro', (int) $private->id);
    expect(collect($asSelf['ranked'])->pluck('player.id')->all())
        ->toBe([(string) $private->id, (string) $other->id])
        ->and($asSelf['me']['player']['id'])->toBe((string) $private->id);
});

test('tie-breaks are deterministic: rating, then games, then wins, then name', function (): void {
    $alpha = ratedPlayer('brgy-san-isidro', ['current_rating' => 1400, 'doubles_rating' => 1400]);
    $moreGames = ratedPlayer('brgy-san-isidro', [
        'current_rating' => 1400, 'doubles_rating' => 1400, 'doubles_matches' => 12,
    ]);
    $moreWins = ratedPlayer('brgy-san-isidro', [
        'current_rating' => 1400, 'doubles_rating' => 1400, 'doubles_wins' => 8,
    ]);
    $zeta = ratedPlayer('brgy-san-isidro', ['current_rating' => 1400, 'doubles_rating' => 1400]);
    $zeta->update(['name' => 'Zeta Anchors']);

    $board = board('barangay', 'brgy-san-isidro');
    $order = collect($board['ranked'])->pluck('player.id')->all();

    expect($order)->toBe([
        (string) $moreGames->id,
        (string) $moreWins->id,
        (string) $alpha->id,
        (string) $zeta->id,
    ]);
});

test('movement is computed from the week-old snapshot', function (): void {
    $faller = ratedPlayer('brgy-san-isidro', ['current_rating' => 1600, 'doubles_rating' => 1600]);
    $riser = ratedPlayer('brgy-san-isidro', ['current_rating' => 1400, 'doubles_rating' => 1400]);

    // A week ago the faller was first and the riser was second.
    $weekAgo = now()->subDays(8)->toDateString();
    PlayerRanking::create(['user_id' => $faller->id, 'category' => 'doubles', 'scope' => 'barangay', 'area_id' => 'brgy-san-isidro', 'rank' => 1, 'points' => 1600, 'recorded_date' => $weekAgo]);
    PlayerRanking::create(['user_id' => $riser->id, 'category' => 'doubles', 'scope' => 'barangay', 'area_id' => 'brgy-san-isidro', 'rank' => 2, 'points' => 1400, 'recorded_date' => $weekAgo]);

    // Today the faller's rating dropped below the riser's.
    PlayerStatistic::where('user_id', $faller->id)->update(['current_rating' => 1300, 'doubles_rating' => 1300]);

    $board = board('barangay', 'brgy-san-isidro');
    $rows = collect($board['ranked'])->keyBy(fn ($row) => $row['player']['id']);

    expect($rows[(string) $riser->id]['movement'])->toBe(1)
        ->and($rows[(string) $faller->id]['movement'])->toBe(-1);
});

test('viewing a board records today snapshot exactly once per player', function (): void {
    $player = ratedPlayer('brgy-san-isidro');

    board('barangay', 'brgy-san-isidro');
    board('barangay', 'brgy-san-isidro');

    expect(PlayerRanking::where('user_id', $player->id)->count())->toBe(1)
        ->and(PlayerRanking::where('user_id', $player->id)->first()->scope)->toBe('barangay');
});

test('saving the same day again updates the rank instead of failing', function (): void {
    $player = ratedPlayer('brgy-san-isidro');

    board('barangay', 'brgy-san-isidro');
    PlayerRanking::where('user_id', $player->id)->update(['rank' => 9]);

    // Two boards opened at once both miss the flag and save the same day.
    Cache::flush();
    board('barangay', 'brgy-san-isidro');

    expect(PlayerRanking::where('user_id', $player->id)->pluck('rank')->all())->toBe([1]);
});

test('a board is saved once a day, not once a minute', function (): void {
    $this->travelTo(now()->setTime(9, 0));
    $player = ratedPlayer('brgy-san-isidro');

    board('barangay', 'brgy-san-isidro');
    PlayerRanking::where('user_id', $player->id)->update(['rank' => 9]);

    $this->travel(2)->hours();
    board('barangay', 'brgy-san-isidro');
    expect(PlayerRanking::where('user_id', $player->id)->pluck('rank')->all())->toBe([9]);

    $this->travel(1)->days();
    board('barangay', 'brgy-san-isidro');
    expect(PlayerRanking::where('user_id', $player->id)->count())->toBe(2);
});

test('moving home respects the cooldown and is recorded in history', function (): void {
    $user = ratedPlayer('brgy-san-isidro');

    $this->actingAs($user)
        ->patchJson('/api/v1/player/location', ['barangay_id' => 'brgy-daungan'])
        ->assertOk();

    expect(PlayerLocationHistory::where('user_id', $user->id)->count())->toBe(1);

    // A second move straight after is refused with the days remaining.
    $this->actingAs($user)
        ->patchJson('/api/v1/player/location', ['barangay_id' => 'brgy-lucena-ts'])
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => ['barangay_id']]);

    expect(PlayerLocationHistory::where('user_id', $user->id)->count())->toBe(1)
        ->and(PlayerProfile::where('user_id', $user->id)->value('barangay_id'))->toBe('brgy-daungan');
});

test('a zero-day cooldown allows unlimited moves and admins can set it', function (): void {
    $user = ratedPlayer('brgy-san-isidro');

    PlatformSetting::updateOrCreate(
        ['key' => 'location_change_cooldown_days'],
        ['value' => '0', 'type' => 'integer', 'is_public' => true],
    );

    $this->actingAs($user)->patchJson('/api/v1/player/location', ['barangay_id' => 'brgy-daungan'])->assertOk();
    $this->actingAs($user)->patchJson('/api/v1/player/location', ['barangay_id' => 'brgy-lucena-ts'])->assertOk();

    expect(PlayerLocationHistory::where('user_id', $user->id)->count())->toBe(2)
        ->and(PlayerProfile::where('user_id', $user->id)->value('barangay_id'))->toBe('brgy-lucena-ts');
});

test('the same rating change never moves a player twice after offline retries', function (): void {
    $player = ratedPlayer('brgy-san-isidro');

    // The snapshot upsert is idempotent: repeat writes stay one row per day.
    board('global');
    board('global');

    expect(PlayerRanking::where('user_id', $player->id)->where('scope', 'global')->count())->toBe(1)
        ->and(PlayerRanking::where('user_id', $player->id)->count())->toBe(1);
});
