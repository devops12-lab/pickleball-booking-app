<?php

use App\Services\OpenPlay\FairnessCalculator;
use App\Support\OpenPlay\ParticipantMetrics;

beforeEach(function () {
    $this->calculator = new FairnessCalculator;
});

test('player waiting longest gets highest score', function () {
    $longWait = new ParticipantMetrics(
        waitingSeconds: 600,
        gamesPlayed: 2,
        uniquePartners: 2,
        totalPossiblePartners: 7,
        uniqueOpponents: 2,
        totalPossibleOpponents: 7,
        skillRating: null,
        sessionAvgRating: null,
    );

    $shortWait = new ParticipantMetrics(
        waitingSeconds: 60,
        gamesPlayed: 2,
        uniquePartners: 2,
        totalPossiblePartners: 7,
        uniqueOpponents: 2,
        totalPossibleOpponents: 7,
        skillRating: null,
        sessionAvgRating: null,
    );

    $weights = FairnessCalculator::DEFAULT_WEIGHTS;

    $longScore = $this->calculator->calculate($weights, $longWait, 600, 5, 300.0);
    $shortScore = $this->calculator->calculate($weights, $shortWait, 600, 5, 300.0);

    expect($longScore)->toBeGreaterThan($shortScore);
});

test('player with fewer games gets higher score', function () {
    $fewGames = new ParticipantMetrics(
        waitingSeconds: 300,
        gamesPlayed: 0,
        uniquePartners: 0,
        totalPossiblePartners: 7,
        uniqueOpponents: 0,
        totalPossibleOpponents: 7,
        skillRating: null,
        sessionAvgRating: null,
    );

    $manyGames = new ParticipantMetrics(
        waitingSeconds: 300,
        gamesPlayed: 5,
        uniquePartners: 5,
        totalPossiblePartners: 7,
        uniqueOpponents: 5,
        totalPossibleOpponents: 7,
        skillRating: null,
        sessionAvgRating: null,
    );

    $weights = FairnessCalculator::DEFAULT_WEIGHTS;

    $fewScore = $this->calculator->calculate($weights, $fewGames, 300, 5, 300.0);
    $manyScore = $this->calculator->calculate($weights, $manyGames, 300, 5, 300.0);

    expect($fewScore)->toBeGreaterThan($manyScore);
});

test('anti starvation multiplier applied when waiting more than 2x average', function () {
    $starving = new ParticipantMetrics(
        waitingSeconds: 700,
        gamesPlayed: 1,
        uniquePartners: 1,
        totalPossiblePartners: 7,
        uniqueOpponents: 1,
        totalPossibleOpponents: 7,
        skillRating: null,
        sessionAvgRating: null,
    );

    $weights = FairnessCalculator::DEFAULT_WEIGHTS;

    // With avg wait = 300, 700 > 2*300 = 600 → starvation multiplier applied
    $starvingScore = $this->calculator->calculate($weights, $starving, 700, 3, 300.0);

    // Same player but avg wait is high enough that they're not starving
    $normalScore = $this->calculator->calculate($weights, $starving, 700, 3, 400.0);

    expect($starvingScore)->toBeGreaterThan($normalScore);
});

test('score is between 0 and 1 for normal participants', function () {
    $normal = new ParticipantMetrics(
        waitingSeconds: 180,
        gamesPlayed: 2,
        uniquePartners: 3,
        totalPossiblePartners: 7,
        uniqueOpponents: 4,
        totalPossibleOpponents: 7,
        skillRating: 1200.0,
        sessionAvgRating: 1250.0,
    );

    $score = $this->calculator->calculate(
        FairnessCalculator::DEFAULT_WEIGHTS,
        $normal,
        600,
        5,
        300.0,
    );

    expect($score)->toBeGreaterThanOrEqual(0.0)->toBeLessThanOrEqual(1.0);
});

test('all weights summing to 1 produces valid output', function () {
    $weights = FairnessCalculator::DEFAULT_WEIGHTS;
    $sum = array_sum($weights);

    expect($sum)->toEqualWithDelta(1.0, 0.000001);
});

test('custom weights override defaults', function () {
    $heavyWait = new ParticipantMetrics(
        waitingSeconds: 600,
        gamesPlayed: 5,
        uniquePartners: 7,
        totalPossiblePartners: 7,
        uniqueOpponents: 7,
        totalPossibleOpponents: 7,
        skillRating: null,
        sessionAvgRating: null,
    );

    // Custom: waiting time gets 90% weight
    $customWeights = [
        'waiting_time' => 0.90,
        'games_played' => 0.025,
        'partner_diversity' => 0.025,
        'opponent_diversity' => 0.025,
        'skill_balance' => 0.025,
    ];

    $customScore = $this->calculator->calculate($customWeights, $heavyWait, 600, 5, 300.0);
    $defaultScore = $this->calculator->calculate(FairnessCalculator::DEFAULT_WEIGHTS, $heavyWait, 600, 5, 300.0);

    // With 90% weight on waiting time and max wait, the custom score should be higher
    // since the player has max waiting (score 1.0 * 0.9 = 0.9) vs default (1.0 * 0.35 = 0.35)
    expect($customScore)->toBeGreaterThan($defaultScore);
});

test('zero max values produce valid scores without division by zero', function () {
    $first = new ParticipantMetrics(
        waitingSeconds: 0,
        gamesPlayed: 0,
        uniquePartners: 0,
        totalPossiblePartners: 0,
        uniqueOpponents: 0,
        totalPossibleOpponents: 0,
        skillRating: null,
        sessionAvgRating: null,
    );

    $score = $this->calculator->calculate(
        FairnessCalculator::DEFAULT_WEIGHTS,
        $first,
        0,
        0,
        0.0,
    );

    expect($score)->toBeFloat()->toBeGreaterThanOrEqual(0.0);
});
