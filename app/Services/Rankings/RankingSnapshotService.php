<?php

namespace App\Services\Rankings;

use App\Models\PlayerRanking;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Daily leaderboard snapshots in `player_rankings`, and the week-over-week
 * movement read back from them. Writes are upserts keyed by
 * (user, category, scope, area, recorded_date), so retries and repeated
 * board views can never create duplicate rows.
 */
class RankingSnapshotService
{
    /** How far back "movement" compares: this many days of rank history. */
    public const MOVEMENT_DAYS = 7;

    /**
     * Record today's rank for every ranked row on one board. Runs at most once
     * per board per day (cache-flagged); the upsert keeps it idempotent anyway.
     *
     * @param  Collection<int, array<string, mixed>>  $ranked  The board's ranked rows (rank >= 1).
     */
    public function record(string $type, string $scope, string $areaId, Collection $ranked): void
    {
        if ($ranked->isEmpty()) {
            return;
        }

        $flag = 'rankings:snap:'.md5($type.'|'.$scope.'|'.$areaId.'|'.now()->toDateString());

        if (Cache::has($flag)) {
            return;
        }

        // Same stored form as the model's date cast, so a row saved earlier today matches.
        $today = (new PlayerRanking)->fromDateTime(now()->startOfDay());

        $rows = $ranked->map(fn (array $row): array => [
            'user_id' => (int) $row['player']['id'],
            'category' => $type,
            'scope' => $scope,
            'area_id' => $areaId,
            'recorded_date' => $today,
            'rank' => (int) $row['rank'],
            'points' => (int) $row['rating'],
        ]);

        // One statement per batch: two people opening a board at once cannot collide.
        foreach ($rows->chunk(500) as $batch) {
            PlayerRanking::query()->upsert(
                $batch->values()->all(),
                ['user_id', 'category', 'scope', 'area_id', 'recorded_date'],
                ['rank', 'points'],
            );
        }

        // Hold the flag until midnight, so tomorrow starts a fresh snapshot.
        Cache::put($flag, true, now()->endOfDay());
    }

    /**
     * The ranks each player held on the newest snapshot at least
     * `MOVEMENT_DAYS` old, as user_id => rank. Empty when history is young.
     *
     * @return array<int, int>
     */
    public function previousRanks(string $type, string $scope, string $areaId): array
    {
        $cutoff = now()->subDays(self::MOVEMENT_DAYS)->toDateString();

        $latestDate = PlayerRanking::query()
            ->where('category', $type)
            ->where('scope', $scope)
            ->where('area_id', $areaId)
            ->whereDate('recorded_date', '<=', $cutoff)
            ->max('recorded_date');

        if ($latestDate === null) {
            return [];
        }

        // SQLite hands back the stored timestamp ("…T00:00:00.000000Z"); compare
        // the calendar date only.
        $latestDate = Carbon::parse($latestDate)->toDateString();

        return PlayerRanking::query()
            ->where('category', $type)
            ->where('scope', $scope)
            ->where('area_id', $areaId)
            ->whereDate('recorded_date', $latestDate)
            ->pluck('rank', 'user_id')
            ->map(fn ($rank): int => (int) $rank)
            ->all();
    }
}
