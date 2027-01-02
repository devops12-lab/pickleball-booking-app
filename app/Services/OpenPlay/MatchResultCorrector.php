<?php

namespace App\Services\OpenPlay;

use App\Enums\CompetitionStage;
use App\Enums\MatchLifecycleStatus;
use App\Enums\SessionStatus;
use App\Models\GameMatch;
use App\Models\MatchResultAudit;
use App\Models\MatchResultSubmission;
use App\Models\OpenPlayGroup;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlayQualificationSnapshot;
use App\Models\OpenPlaySession;
use App\Support\Compat\MatchEngine;
use App\Support\Compat\NotificationService;
use App\Support\OpenPlay\ResultConflictException;
use App\Support\OpenPlay\RetriesTransactions;

/**
 * Changes a final open play result safely, and handles the scores that
 * players and umpires send in when they disagree with it.
 *
 * Every message thrown here is safe to show to users.
 */
class MatchResultCorrector
{
    use RetriesTransactions;

    public function __construct(
        private readonly MatchLifecycleManager $matchLifecycleManager,
        private readonly PlayoffBracketEngine $playoffBracketEngine,
    ) {}

    /**
     * Replace the final result. Standings, player totals and the playoff
     * bracket follow the new result, or nothing changes at all.
     *
     * @return bool True when the result changed, false when it was already the same.
     *
     * @throws ResultConflictException When the result can no longer be changed.
     */
    public function correct(OpenPlayMatch $match, ?string $score, int $winnerSide, int $actorId, ?string $reason = null): bool
    {
        $score = $score === null || trim($score) === '' ? null : trim($score);

        $winnerChanged = $this->transaction(function () use ($match, $score, $winnerSide, $actorId, $reason): ?bool {
            $locked = OpenPlayMatch::query()->lockForUpdate()->findOrFail($match->id);
            $session = OpenPlaySession::query()->lockForUpdate()->findOrFail($locked->open_play_session_id);

            $this->ensureHasFinalResult($locked, $session);

            $previous = ['score' => $locked->score, 'winner_side' => $locked->winner_side];
            $winnerChanged = (int) $locked->winner_side !== $winnerSide;

            if (! $winnerChanged && ($score === null || $score === $locked->score)) {
                $this->approveMatchingSubmissions($locked, $actorId);

                return null;
            }

            $isPlayoff = $locked->stage === 'playoff';

            if (! $isPlayoff && $this->standingsAreFrozen($locked)) {
                throw new ResultConflictException("The playoffs already use these standings, so this result can't be changed.");
            }

            $wasFinished = $this->bracketStage($locked) === CompetitionStage::Completed;

            if ($isPlayoff && $winnerChanged) {
                $this->playoffBracketEngine->undoAdvancement($locked);
            }

            $locked->score = $score;
            $locked->winner_side = $winnerSide;
            $locked->version = ((int) $locked->version) + 1;
            $locked->save();

            if ($locked->match_id !== null) {
                $gameMatch = GameMatch::query()->find($locked->match_id);

                if ($gameMatch !== null) {
                    MatchEngine::applyHostResult($gameMatch, $actorId, $winnerSide, $score ?? '');
                }
            }

            if ($isPlayoff && $winnerChanged) {
                $this->playoffBracketEngine->advanceFromCompletedMatch($locked, $actorId);

                if ($wasFinished
                    && $session->status->isTerminal()
                    && $this->bracketStage($locked) !== CompetitionStage::Completed) {
                    throw new ResultConflictException("This winner would need another match, but the session has ended, so it can't be changed.");
                }
            }

            MatchResultAudit::query()->create([
                'entity_type' => 'open_play_match',
                'entity_id' => $locked->id,
                'actor_id' => $actorId,
                'action' => 'score_corrected',
                'previous_state' => $previous,
                'new_state' => ['score' => $score, 'winner_side' => $winnerSide],
                'notes' => $reason,
            ]);

            $this->approveMatchingSubmissions($locked, $actorId);

            return $winnerChanged;
        });

        if ($winnerChanged === true) {
            $this->notifyPlayers($match->fresh(), $actorId);
        }

        return $winnerChanged !== null;
    }

    /**
     * Keep a score from a player or umpire who disagrees with the result, so
     * the host can check it.
     *
     * @throws ResultConflictException When there is nothing to review.
     */
    public function requestCorrection(OpenPlayMatch $match, ?string $score, int $winnerSide, int $userId): void
    {
        $this->ensureHasFinalResult($match, $match->session);

        $gameMatch = $match->match_id === null ? null : GameMatch::query()->find($match->match_id);

        if (! $this->matchLifecycleManager->reportConflictingResult($match, $gameMatch, $userId, $score, $winnerSide)) {
            throw new ResultConflictException('That is already the recorded result.');
        }
    }

    /**
     * Settle a score that is waiting for the host.
     *
     * @throws ResultConflictException When it was already settled, or the result can't change.
     */
    public function review(MatchResultSubmission $submission, bool $approve, int $actorId): void
    {
        $settled = $this->transaction(function () use ($submission, $approve, $actorId): MatchResultSubmission {
            $locked = MatchResultSubmission::query()->lockForUpdate()->findOrFail($submission->id);

            if ($locked->status !== MatchResultSubmission::STATUS_PENDING) {
                throw new ResultConflictException('This score was already checked.');
            }

            $locked->status = $approve
                ? MatchResultSubmission::STATUS_APPROVED
                : MatchResultSubmission::STATUS_REJECTED;
            $locked->reviewed_by = $actorId;
            $locked->reviewed_at = now();
            $locked->save();

            if ($approve) {
                $this->correct(
                    $locked->openPlayMatch,
                    $locked->score,
                    $locked->winner_side,
                    $actorId,
                    'Approved a submitted score',
                );
            }

            return $locked;
        });

        if ($settled->submitted_by === null || (int) $settled->submitted_by === $actorId) {
            return;
        }

        $match = $settled->openPlayMatch()->with('session')->first();

        NotificationService::notify(
            (int) $settled->submitted_by,
            'matches',
            'result_reviewed',
            $approve ? 'Your score was accepted' : 'The recorded result stays',
            sprintf(
                $approve
                    ? 'The host of %s changed the result to the score you sent.'
                    : 'The host of %s checked the score you sent and kept the recorded result.',
                $match?->session?->title ?? 'your session',
            ),
            OpenPlaySession::publicPathFor($match?->open_play_session_id),
        );
    }

    private function ensureHasFinalResult(OpenPlayMatch $match, OpenPlaySession $session): void
    {
        if ($session->status === SessionStatus::Cancelled) {
            throw new ResultConflictException("This session was cancelled, so its results can't be changed.");
        }

        if ($match->status !== MatchLifecycleStatus::Completed || $match->winner_side === null) {
            throw new ResultConflictException("This match doesn't have a final result yet.");
        }

        if ($match->is_bye) {
            throw new ResultConflictException('This team moved on without an opponent, so there is no result to change.');
        }
    }

    /** Each group locks its own standings, and a session-wide bracket locks everyone's. */
    private function standingsAreFrozen(OpenPlayMatch $match): bool
    {
        return OpenPlayQualificationSnapshot::query()
            ->where('open_play_session_id', $match->open_play_session_id)
            ->where(fn ($query) => $query->whereNull('open_play_group_id')->orWhere('open_play_group_id', $match->open_play_group_id))
            ->exists();
    }

    /** How far the bracket this match belongs to is, read fresh. */
    private function bracketStage(OpenPlayMatch $match): CompetitionStage
    {
        $scope = $match->open_play_group_id === null
            ? OpenPlaySession::query()->findOrFail($match->open_play_session_id)
            : OpenPlayGroup::query()->findOrFail($match->open_play_group_id);

        return $scope->competitionStage();
    }

    /**
     * A waiting score that agrees with the result needs no more checking.
     */
    private function approveMatchingSubmissions(OpenPlayMatch $match, int $actorId): void
    {
        MatchResultSubmission::query()
            ->where('open_play_match_id', $match->id)
            ->where('status', MatchResultSubmission::STATUS_PENDING)
            ->where('winner_side', $match->winner_side)
            ->where(fn ($query) => $query->whereNull('score')->orWhere('score', $match->score))
            ->update([
                'status' => MatchResultSubmission::STATUS_APPROVED,
                'reviewed_by' => $actorId,
                'reviewed_at' => now(),
            ]);
    }

    private function notifyPlayers(OpenPlayMatch $match, int $actorId): void
    {
        $winners = $match->winner_side === 0 ? $match->team_a : $match->team_b;
        $title = $match->session?->title ?? 'your session';
        $link = OpenPlaySession::publicPathFor($match->open_play_session_id);

        OpenPlayParticipant::query()
            ->whereIn('id', $match->allPlayerIds())
            ->whereNotNull('user_id')
            ->where('user_id', '!=', $actorId)
            ->get()
            ->each(fn (OpenPlayParticipant $participant) => NotificationService::notify(
                (int) $participant->user_id,
                'matches',
                'result_corrected',
                'A match result was corrected',
                in_array((int) $participant->id, array_map('intval', $winners ?? []), true)
                    ? "The host of {$title} corrected a result. Your team is now the winner."
                    : "The host of {$title} corrected a result. The other team is now the winner.",
                $link,
            ));
    }
}
