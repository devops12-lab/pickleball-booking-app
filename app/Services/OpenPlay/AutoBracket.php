<?php

namespace App\Services\OpenPlay;

use App\Enums\AutomationMode;
use App\Enums\CompetitionStage;
use App\Enums\ParticipantState;
use App\Models\OpenPlayGroup;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Support\OpenPlay\GroupPlayoffs;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Decides when a bracket starts by itself: after everyone's games, or with the session
 * when there are no games first. Each skill group is on its own, so one never waits for
 * another. Fixed partners have to be paired by the host before anything starts.
 */
class AutoBracket
{
    public function __construct(
        private readonly QualificationService $qualification,
        private readonly PlayoffBracketEngine $engine,
        private readonly MatchmakingEngine $matchmaking,
    ) {}

    /** No games first: everyone who is here goes into the bracket. */
    public static function isStraight(OpenPlaySession $session, ?OpenPlayGroup $group): bool
    {
        $config = GroupPlayoffs::config($session, $group);

        return ! empty($config['enabled']) && ($config['entry'] ?? null) === 'straight';
    }

    /** Whether everyone here has a partner. Always so when partners change or there are none. */
    public static function hasSettledPairs(OpenPlaySession $session, ?OpenPlayGroup $group = null): bool
    {
        return FixedPairs::withoutPartner($session)
            ->where('status', 'checked_in')
            ->when($group !== null, fn (Collection $people): Collection => $people->where('open_play_group_id', $group->id))
            ->isEmpty();
    }

    /**
     * Start the brackets that have no games first, or hold them for the host.
     *
     * @return list<string> What kept a bracket from starting.
     */
    public function startStraight(OpenPlaySession $session, ?int $actorId = null): array
    {
        $problems = [];

        foreach ($this->scopes($session) as $group) {
            $stage = ($group ?? $session)->competitionStage();

            if (! self::isStraight($session, $group) || ! in_array($stage, [CompetitionStage::Qualifying, CompetitionStage::PlayoffPending], true)) {
                continue;
            }

            if (! $this->startsByItself($session, $group)) {
                $this->hold($session, $group);
            } elseif (! self::hasSettledPairs($session, $group)) {
                $this->hold($session, $group);
                $problems[] = $this->named($group).' starts once every player has a partner.';
            } elseif (! $this->generate($session, $group, $actorId)) {
                $problems[] = $this->named($group).' needs more players. Check them in, then make the bracket.';
            }
        }

        return $problems;
    }

    /**
     * Move one line on to its bracket once its games are done.
     *
     * @return bool|null True when it moved on, false when its bracket couldn't be made, null when there is nothing to do.
     */
    public function finishGames(OpenPlaySession $session, ?OpenPlayGroup $group, ?int $actorId = null, bool $nothingPlanned = false): ?bool
    {
        if (($group ?? $session)->competitionStage() !== CompetitionStage::Qualifying) {
            return null;
        }

        $status = $this->qualification->qualifyingStatus($session, $group);

        if (! $status['playoffs_enabled']
            || ! ($status['is_qualifying_complete'] || ($nothingPlanned && $this->isPlayedOut($session, $group, $status)))) {
            return null;
        }

        if (! $this->startsByItself($session, $group)) {
            $this->hold($session, $group);

            return true;
        }

        // Someone still needs a partner. Their games come first once the host pairs them.
        if (! self::hasSettledPairs($session, $group)) {
            return null;
        }

        return $this->generate($session, $group, $actorId);
    }

    /**
     * Nobody left to match: with six players and three games each, two of them can't
     * reach three. They don't hold up everyone else.
     *
     * @param  array<string, mixed>  $status
     */
    private function isPlayedOut(OpenPlaySession $session, ?OpenPlayGroup $group, array $status): bool
    {
        $target = $status['target_games_per_player'];

        if ($target === null || $status['completed_qualifying_matches'] === 0 || $status['active_qualifying_matches'] > 0 || $status['proposed_matches'] > 0) {
            return false;
        }

        $isSomeoneAway = $this->qualification->arrived($session, $group)->contains(
            fn (OpenPlayParticipant $p): bool => (int) $p->games_played < $target
                && ($p->participant_state !== ParticipantState::Waiting || $p->rest_until?->isFuture()),
        );

        return ! $isSomeoneAway && $this->matchmaking->generateMatchups($session, 1, $group)->isEmpty();
    }

    private function generate(OpenPlaySession $session, ?OpenPlayGroup $group, ?int $actorId): bool
    {
        try {
            $this->engine->generateBracket($session, $actorId, group: $group);

            return true;
        } catch (\Throwable $e) {
            $this->hold($session, $group);
            Log::warning('AutoBracket: bracket not made', [
                'session_id' => $session->id,
                'group_id' => $group?->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    private function startsByItself(OpenPlaySession $session, ?OpenPlayGroup $group): bool
    {
        return $session->automationMode() === AutomationMode::FullAuto
            && ! empty(GroupPlayoffs::config($session, $group)['auto_generate']);
    }

    /** No more regular games. The host makes the bracket. */
    private function hold(OpenPlaySession $session, ?OpenPlayGroup $group): void
    {
        $scope = $group ?? $session;
        $scope->competition_stage = CompetitionStage::PlayoffPending->value;
        $scope->save();
    }

    /** @return list<OpenPlayGroup|null> */
    private function scopes(OpenPlaySession $session): array
    {
        $groups = $session->groups()->with('courts')->orderBy('sort_order')->get()->all();

        return GroupPlayoffs::canRunSessionWide($session) ? [null, ...$groups] : $groups;
    }

    private function named(?OpenPlayGroup $group): string
    {
        return $group === null ? 'The bracket' : "The {$group->name} bracket";
    }
}
