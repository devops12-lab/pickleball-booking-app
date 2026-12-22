<?php

namespace App\Services\OpenPlay;

/**
 * Validates Open Play session configuration feasibility before start or update.
 *
 * Prevents impossible or contradictory qualifying & playoff setups (e.g., qualifying
 * more players than max_participants, odd doubles playoff counts, or unachievable
 * match counts within the configured court-hour capacity).
 */
class SessionFeasibilityValidator
{
    /**
     * @param  array<string, mixed>  $config
     * @return array{
     *     feasible: bool,
     *     errors: list<string>,
     *     warnings: list<string>,
     *     estimates: array{
     *         players_per_match: int,
     *         estimated_qualifying_matches: int|null,
     *         estimated_playoff_matches: int,
     *         estimated_total_minutes: int|null,
     *         session_duration_minutes: int|null
     *     }
     * }
     */
    public function validate(array $config): array
    {
        $errors = [];
        $warnings = [];

        $playMode = (string) ($config['play_mode'] ?? 'doubles');
        $playersPerMatch = $playMode === 'singles' ? 2 : 4;
        $teamSize = intdiv($playersPerMatch, 2);

        $maxParticipants = max(0, (int) ($config['max_participants'] ?? $config['capacity'] ?? 0));
        $minParticipants = max(0, (int) ($config['min_participants'] ?? $playersPerMatch));
        $courtCount = max(
            1,
            (int) ($config['court_count'] ?? (is_array($config['court_ids'] ?? null) ? count($config['court_ids']) : 1)),
        );
        $durationMinutes = isset($config['duration_minutes']) ? (int) $config['duration_minutes'] : null;
        $avgMatchMinutes = max(8, (int) ($config['avg_match_minutes'] ?? 15));

        $minQualGames = isset($config['min_qualifying_games']) ? (int) $config['min_qualifying_games'] : null;
        $maxQualGames = isset($config['max_qualifying_games']) ? (int) $config['max_qualifying_games'] : null;

        if ($maxParticipants < $playersPerMatch) {
            $errors[] = "Maximum participants ({$maxParticipants}) must be at least {$playersPerMatch} for {$playMode}.";
        }

        if ($minParticipants > $maxParticipants && $maxParticipants > 0) {
            $errors[] = "Minimum participants ({$minParticipants}) cannot exceed maximum participants ({$maxParticipants}).";
        }

        if ($minQualGames !== null && $maxQualGames !== null && $minQualGames > $maxQualGames) {
            $errors[] = "Minimum qualifying games ({$minQualGames}) cannot exceed maximum qualifying games ({$maxQualGames}).";
        }

        $estimatedQualMatches = null;
        if ($maxQualGames !== null && $maxParticipants >= $playersPerMatch) {
            $totalPlayerSlots = $maxParticipants * $maxQualGames;
            if ($totalPlayerSlots % $playersPerMatch !== 0) {
                $warnings[] = "With {$maxParticipants} players and {$maxQualGames} games each ({$totalPlayerSlots} player-slots), some players may finish 1 game short to keep {$playersPerMatch}-player matches full.";
            }
            $estimatedQualMatches = (int) ceil($totalPlayerSlots / $playersPerMatch);
        }

        // Playoff feasibility
        $playoff = is_array($config['playoff_config'] ?? null) ? $config['playoff_config'] : [];
        $playoffsEnabled = (bool) ($playoff['enabled'] ?? false);
        $estimatedPlayoffMatches = 0;

        if ($playoffsEnabled) {
            $qualifyCount = (int) ($playoff['qualify_count'] ?? ($playMode === 'singles' ? 4 : 8));
            $bracketFormat = (string) ($playoff['bracket_format'] ?? $playoff['format'] ?? 'single_elimination');
            $thirdPlace = (bool) ($playoff['third_place_match'] ?? false);

            if ($qualifyCount < $playersPerMatch) {
                $errors[] = "Playoff qualification count ({$qualifyCount}) must be at least {$playersPerMatch} for {$playMode}.";
            }

            if ($maxParticipants > 0 && $qualifyCount > $maxParticipants) {
                $errors[] = "Playoff qualification count ({$qualifyCount}) cannot exceed maximum participants ({$maxParticipants}).";
            }

            if ($playMode === 'doubles' && $qualifyCount % 2 !== 0) {
                $errors[] = "Doubles playoff qualification count ({$qualifyCount}) must be an even number so complete teams can be formed.";
            }

            $teamCount = intdiv($qualifyCount, $teamSize);
            if ($teamCount >= 2) {
                if ($bracketFormat === 'double_elimination') {
                    // Double elimination: 2N - 1 matches (with potential grand final reset)
                    $estimatedPlayoffMatches = ($teamCount * 2) - 1;
                } elseif ($bracketFormat === 'championship_only') {
                    $estimatedPlayoffMatches = 1;
                } else {
                    $estimatedPlayoffMatches = ($teamCount - 1) + ($thirdPlace && $teamCount >= 4 ? 1 : 0);
                }
            }
        }

        // Duration capacity estimate
        $estimatedTotalMinutes = null;
        if ($estimatedQualMatches !== null || $estimatedPlayoffMatches > 0) {
            $totalMatches = ($estimatedQualMatches ?? 0) + $estimatedPlayoffMatches;
            $waves = (int) ceil($totalMatches / $courtCount);
            $estimatedTotalMinutes = $waves * $avgMatchMinutes;

            if ($durationMinutes !== null && $durationMinutes > 0 && $estimatedTotalMinutes > (int) ($durationMinutes * 1.15)) {
                $warnings[] = "Estimated play time (~{$estimatedTotalMinutes} min across {$courtCount} court(s)) exceeds the scheduled {$durationMinutes}-minute session window.";
            }
        }

        return [
            'feasible' => $errors === [],
            'valid' => $errors === [],
            'errors' => $errors,
            'warnings' => $warnings,
            'estimates' => [
                'players_per_match' => $playersPerMatch,
                'estimated_qualifying_matches' => $estimatedQualMatches,
                'estimated_playoff_matches' => $estimatedPlayoffMatches,
                'estimated_total_minutes' => $estimatedTotalMinutes,
                'session_duration_minutes' => $durationMinutes,
            ],
        ];
    }
}
