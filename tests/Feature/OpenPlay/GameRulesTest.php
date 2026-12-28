<?php

use App\Models\OpenPlayGroup;
use App\Models\OpenPlaySession;
use App\Support\Compat\MatchScoring;
use App\Support\OpenPlay\GameRules;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/** Rallies that take a rally-scored game to a score. */
function ralliesTo(int $a, int $b): array
{
    $level = min($a, $b);
    $rallies = [];

    for ($i = 0; $i < $level; $i++) {
        array_push($rallies, 0, 1);
    }

    array_push($rallies, ...array_fill(0, max($a, $b) - $level, $a > $b ? 0 : 1));

    return array_map(fn (int $side): array => ['type' => 'rally', 'winner' => $side], $rallies);
}

test('a cap ends a close game', function (int $a, int $b, ?int $cap, ?int $winner): void {
    $format = ['target' => 11, 'win_by' => 2, 'best_of' => 1, 'scoring' => 'rally'] + ($cap === null ? [] : ['cap' => $cap]);

    expect(MatchScoring::replay(ralliesTo($a, $b), $format, 'doubles')['winner'])->toBe($winner);
})->with([
    'no cap plays on' => [15, 14, null, null],
    'one short of the cap plays on' => [14, 13, 15, null],
    'the cap decides by one point' => [15, 14, 15, 0],
    'a clear win still ends at the target' => [11, 5, 15, 0],
    'a cap at the target is sudden death' => [10, 11, 11, 1],
]);

test('either side can be on match point just below the cap', function (): void {
    $format = ['target' => 11, 'win_by' => 2, 'best_of' => 1, 'scoring' => 'rally', 'cap' => 13];

    expect(MatchScoring::replay(ralliesTo(12, 12), $format, 'doubles')['match_point'])->not->toBeNull()
        ->and(MatchScoring::replay(ralliesTo(11, 11), $format, 'doubles')['match_point'])->toBeNull();
});

test("a group uses its own limits, and a session's cap only when it still fits", function (): void {
    $session = OpenPlaySession::factory()->create([
        'queue_config' => ['scoring' => ['target' => 11, 'win_by' => 2, 'cap' => 13, 'time_limit_minutes' => 20]],
    ]);
    $group = fn (array $settings): OpenPlayGroup => new OpenPlayGroup($settings);

    expect(GameRules::for($session))->toMatchArray(['cap' => 13, 'time_limit_minutes' => 20])
        ->and(GameRules::for($session, $group(['score_cap' => 15, 'time_limit_minutes' => 12])))->toMatchArray(['cap' => 15, 'time_limit_minutes' => 12])
        ->and(GameRules::for($session, $group(['target_score' => 15])))->not->toHaveKey('cap');
});
