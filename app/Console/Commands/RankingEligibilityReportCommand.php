<?php

namespace App\Console\Commands;

use App\Models\GameMatch;
use App\Models\MatchRatingChange;
use App\Models\PlayerStatistic;
use App\Models\RatingAdjustment;
use App\Support\Compat\MatchScoring;
use App\Support\Compat\RatingRules;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Shows how the minimum-matches ranking rule affects the players already on
 * CourtFlex. It only reads: no rating, history row or counter is changed.
 *
 * For each player and format it lists the ranking status under the rule, how
 * much their first rated match moved their rating, and the rating they would
 * have if every rated match were replayed under the rule. Recalculating real
 * ratings is a separate, approved step.
 */
class RankingEligibilityReportCommand extends Command
{
    protected $signature = 'rankings:eligibility-report
        {--csv= : Also write every row to this CSV file}
        {--limit=50 : Rows to show on screen}';

    protected $description = 'Read-only report of how the minimum-matches ranking rule affects existing players';

    /** @var list<string> */
    private const COLUMNS = [
        'player_id', 'name', 'format', 'status', 'rated_matches', 'history_matches',
        'rating', 'first_match_change', 'replayed_rating', 'difference', 'manual_adjustment', 'notes',
    ];

    public function handle(): int
    {
        if (! Schema::hasColumn('match_rating_changes', 'revision') || ! Schema::hasColumn('rating_rules', 'minimum_matches')) {
            $this->error('Run the migrations first. This report needs the ranking eligibility columns.');

            return self::FAILURE;
        }

        $rules = RatingRules::current();
        $rows = $this->rows($rules);

        $this->info('Ranking eligibility report. Nothing was changed.');
        $this->line("Players are ranked from rated match {$rules['minimum_matches']} of a format.");
        $this->newLine();

        $this->table(['Format', 'Ranked', 'Provisional', 'Unranked'], collect(['singles', 'doubles'])
            ->map(fn (string $type): array => [
                $type,
                $rows->where('format', $type)->where('status', 'ranked')->count(),
                $rows->where('format', $type)->where('status', 'provisional')->count(),
                $rows->where('format', $type)->where('status', 'unranked')->count(),
            ])
            ->all());

        $rated = $rows->where('rated_matches', '>', 0);
        $this->table(['Check', 'Player formats'], [
            ['First rated match moved the rating', $rated->where('first_match_change', '!=', 0)->count()],
            ['Replayed rating differs from today', $rated->where('difference', '!=', 0)->count()],
            ['Counted matches differ from the history', $rows->filter(fn (array $row): bool => $row['rated_matches'] !== $row['history_matches'])->count()],
            ['Rating set by hand (replay ignores it)', $rated->where('manual_adjustment', 'yes')->count()],
        ]);

        $attention = $rows
            ->filter(fn (array $row): bool => $row['notes'] !== '')
            ->sortByDesc(fn (array $row): int => abs((int) $row['difference']))
            ->values();
        $limit = max(0, (int) $this->option('limit'));

        if ($attention->isNotEmpty() && $limit > 0) {
            $this->newLine();
            $this->line("Players to look at ({$attention->count()}, largest difference first):");
            $this->table(self::COLUMNS, $attention->take($limit)->map(fn (array $row): array => array_values($row))->all());
        }

        if ($path = $this->option('csv')) {
            $this->writeCsv((string) $path, $rows);
            $this->info("Wrote {$rows->count()} rows to {$path}.");
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<string, int>  $rules
     * @return Collection<int, array<string, mixed>>
     */
    private function rows(array $rules): Collection
    {
        $replayed = $this->replay($rules);
        $historyMatches = $this->historyMatchCounts();
        $firstChanges = $this->firstMatchChanges();
        $adjusted = RatingAdjustment::query()
            ->select(['player_id', 'type'])
            ->distinct()
            ->get()
            ->map(fn (RatingAdjustment $row): string => $row->player_id.':'.$row->type)
            ->flip();

        return PlayerStatistic::query()
            ->with('user:id,name')
            ->orderBy('user_id')
            ->get()
            ->flatMap(function (PlayerStatistic $stat) use ($rules, $replayed, $historyMatches, $firstChanges, $adjusted): array {
                return array_map(function (string $type) use ($stat, $rules, $replayed, $historyMatches, $firstChanges, $adjusted): array {
                    $key = $stat->user_id.':'.$type;
                    $games = (int) $stat->{$type.'_matches'};
                    $rating = (int) round((float) ($stat->{$type.'_rating'} ?? $stat->current_rating ?? $rules['initial']));
                    $history = (int) ($historyMatches[$key] ?? 0);
                    $replay = $replayed[$key] ?? null;
                    $firstChange = (int) ($firstChanges[$key] ?? 0);
                    $difference = $replay === null ? 0 : $replay - $rating;
                    $notes = array_filter([
                        $games > 0 && $games < $rules['minimum_matches'] ? 'leaves the official board' : null,
                        $firstChange !== 0 ? 'first match moved the rating' : null,
                        $games !== $history ? 'counted matches differ from the history' : null,
                        $difference !== 0 ? 'replay differs' : null,
                    ]);

                    return [
                        'player_id' => (int) $stat->user_id,
                        'name' => (string) ($stat->user?->name ?? 'Deleted player'),
                        'format' => $type,
                        'status' => RatingRules::status($games, $rules),
                        'rated_matches' => $games,
                        'history_matches' => $history,
                        'rating' => $rating,
                        'first_match_change' => $firstChange,
                        'replayed_rating' => $replay ?? $rating,
                        'difference' => $difference,
                        'manual_adjustment' => isset($adjusted[$key]) ? 'yes' : 'no',
                        'notes' => implode('; ', $notes),
                    ];
                }, ['singles', 'doubles']);
            })
            ->values();
    }

    /**
     * Every finished rated match, oldest first, rated again under the rule from
     * the starting rating. Hand-set ratings are not part of the replay.
     *
     * @param  array<string, int>  $rules
     * @return array<string, int> Keyed "player:format".
     */
    private function replay(array $rules): array
    {
        $ratings = [];
        $games = [];

        GameMatch::query()
            ->with('players')
            ->where('status', 'completed')
            ->where('category', '!=', 'casual')
            ->whereIn('match_type', ['singles', 'doubles'])
            ->whereNotNull('winner_side')
            ->orderByRaw('COALESCE(verified_at, ended_at, created_at)')
            ->orderBy('id')
            ->lazy(500)
            ->each(function (GameMatch $match) use ($rules, &$ratings, &$games): void {
                $type = (string) $match->match_type;
                $teams = [[], []];

                foreach ($match->players as $player) {
                    $key = $player->user_id.':'.$type;
                    $teams[(int) $player->side][] = [
                        'id' => (int) $player->user_id,
                        'rating' => $ratings[$key] ?? (int) $rules['initial'],
                        'games' => $games[$key] ?? 0,
                    ];
                }

                if ($teams[0] === [] || $teams[1] === []) {
                    return;
                }

                foreach (MatchScoring::ratingChanges($teams, (int) $match->winner_side, $rules) as $change) {
                    $key = $change['id'].':'.$type;
                    $before = $games[$key] ?? 0;

                    if (RatingRules::movesRating($before, $rules)) {
                        $ratings[$key] = $change['new'];
                    } else {
                        $ratings[$key] ??= (int) $rules['initial'];
                    }

                    $games[$key] = $before + 1;
                }
            });

        return $ratings;
    }

    /**
     * Rated matches in the history that still count: finished, not voided.
     *
     * @return array<string, int>
     */
    private function historyMatchCounts(): array
    {
        return MatchRatingChange::query()
            ->join('matches', 'matches.id', '=', 'match_rating_changes.match_id')
            ->where('match_rating_changes.kind', 'match')
            ->where('matches.status', 'completed')
            ->groupBy('match_rating_changes.player_id', 'match_rating_changes.type')
            ->get([
                'match_rating_changes.player_id',
                'match_rating_changes.type',
                DB::raw('COUNT(DISTINCT match_rating_changes.match_id) as total'),
            ])
            ->mapWithKeys(fn (MatchRatingChange $row): array => [$row->player_id.':'.$row->type => (int) $row->getAttribute('total')])
            ->all();
    }

    /**
     * How far each player's first rated match of a format moved their rating.
     *
     * @return array<string, int>
     */
    private function firstMatchChanges(): array
    {
        $firstIds = MatchRatingChange::query()
            ->join('matches', 'matches.id', '=', 'match_rating_changes.match_id')
            ->where('match_rating_changes.kind', 'match')
            ->where('match_rating_changes.revision', 0)
            ->where('matches.status', 'completed')
            ->groupBy('match_rating_changes.player_id', 'match_rating_changes.type')
            ->selectRaw('MIN(match_rating_changes.id) as id');

        return MatchRatingChange::query()
            ->whereIn('id', $firstIds)
            ->get(['player_id', 'type', 'change'])
            ->mapWithKeys(fn (MatchRatingChange $row): array => [$row->player_id.':'.$row->type => (int) $row->change])
            ->all();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     */
    private function writeCsv(string $path, Collection $rows): void
    {
        $handle = fopen($path, 'w');

        if ($handle === false) {
            throw new \RuntimeException("Can't write to {$path}.");
        }

        fputcsv($handle, self::COLUMNS, escape: '');

        foreach ($rows as $row) {
            fputcsv($handle, array_values($row), escape: '');
        }

        fclose($handle);
    }
}
