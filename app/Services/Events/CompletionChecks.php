<?php

namespace App\Services\Events;

use App\Enums\MatchLifecycleStatus;
use App\Models\MatchResultSubmission;
use App\Models\OfflineEventHold;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlaySession;
use App\Models\SyncConflict;
use App\Support\OpenPlay\ResultConflictException;
use Illuminate\Support\Collection;

/** What has to be settled before a session can end with a final report. */
class CompletionChecks
{
    /**
     * `blocks` items stop the session from ending. A `can_skip` item does too,
     * unless the host says to end without it.
     *
     * @return list<array{key: string, ok: bool, blocks: bool, can_skip: bool, message: string}>
     */
    public function of(OpenPlaySession $session, ?string $deviceId = null, bool $checksHold = true): array
    {
        $matches = $session->matches()->get();
        $open = $matches->reject(fn (OpenPlayMatch $match): bool => $match->status->isTerminal());
        $playing = $open->reject(fn (OpenPlayMatch $match): bool => $match->status->isPreStart())->count();
        $scores = MatchResultSubmission::query()
            ->where('status', MatchResultSubmission::STATUS_PENDING)
            ->whereIn('open_play_match_id', $matches->modelKeys())
            ->count();
        $bracket = $open->filter(fn (OpenPlayMatch $match): bool => $match->stage === 'playoff' && $match->status->isPreStart())->count();
        $waiting = $open->filter(fn (OpenPlayMatch $match): bool => $match->stage !== 'playoff' && $match->status->isPreStart())->count();
        $unsynced = $this->unsynced($session, $deviceId, $checksHold);
        $finished = $matches->where('status', MatchLifecycleStatus::Completed)->count();

        return [
            $this->item('matches', $playing === 0, 'Every match has its result.', $playing === 1
                ? '1 match is still being played or waiting for its result. Record its result before you end the session.'
                : "{$playing} matches are still being played or waiting for their results. Record the results before you end the session."),
            $this->item('scores', $scores === 0, 'No score is waiting for you to check it.', $scores === 1
                ? '1 score disagrees with the result on record. Check it before you end the session.'
                : "{$scores} scores disagree with the results on record. Check them before you end the session."),
            $this->item('sync', $unsynced === null, 'Nothing is waiting to sync.', (string) $unsynced),
            $this->item('bracket', $bracket === 0, 'No playoff match is left to play.', $bracket === 1
                ? '1 playoff match hasn\'t been played. End the session without it, and it is cancelled.'
                : "{$bracket} playoff matches haven't been played. End the session without them, and they are cancelled.", canSkip: true),
            [
                'key' => 'waiting',
                'ok' => $waiting === 0,
                'blocks' => false,
                'can_skip' => false,
                'message' => $waiting === 0
                    ? 'No match is left waiting to start.'
                    : ($waiting === 1 ? '1 match that never started will be cancelled.' : "{$waiting} matches that never started will be cancelled."),
            ],
            [
                'key' => 'ranking',
                'ok' => true,
                'blocks' => false,
                'can_skip' => false,
                'message' => $session->is_ranked
                    ? $this->ranked($matches, $finished)
                    : "Results here don't count toward rankings.",
            ],
        ];
    }

    /**
     * @throws ResultConflictException When something still has to be settled.
     */
    public function assertCanComplete(OpenPlaySession $session, bool $canSkipBracket): void
    {
        // The route already turns away every device but the one that holds the session.
        foreach ($this->of($session, checksHold: false) as $check) {
            if (! $check['ok'] && $check['blocks'] && ! ($check['can_skip'] && $canSkipBracket)) {
                throw new ResultConflictException($check['message']);
            }
        }
    }

    /**
     * @param  Collection<int, OpenPlayMatch>  $matches
     */
    private function ranked(Collection $matches, int $finished): string
    {
        $counted = $matches->filter(fn (OpenPlayMatch $match): bool => $match->status === MatchLifecycleStatus::Completed && $match->match_id !== null)->count();
        $left = $finished - $counted;

        return $left <= 0
            ? "{$counted} ".($counted === 1 ? 'result counts' : 'results count').' toward rankings.'
            : "{$counted} of {$finished} results count toward rankings. The rest have a guest or no opponent.";
    }

    /** Another device may still hold results for this session, or a change needs a decision. */
    private function unsynced(OpenPlaySession $session, ?string $deviceId, bool $checksHold): ?string
    {
        $hold = OfflineEventHold::query()
            ->live()
            ->where('event_type', OfflineEventHold::EVENT_OPEN_PLAY)
            ->where('event_id', $session->id)
            ->first();

        if ($checksHold && $hold !== null && ($deviceId === null || $hold->device_id !== $deviceId)) {
            return ($hold->device_label ?: 'Another device').' is running this session offline. Sync it and release the session there first.';
        }

        $conflicts = SyncConflict::query()
            ->where('status', SyncConflict::STATUS_OPEN)
            ->where(fn ($about) => $about
                ->where(fn ($own) => $own->where('entity_type', 'open_play_session')->where('entity_id', (string) $session->id))
                ->orWhereIn('local_payload->session_id', [(string) $session->id, $session->id]))
            ->count();

        return match (true) {
            $conflicts === 0 => null,
            $conflicts === 1 => '1 change made offline needs your decision. Review it before you end the session.',
            default => "{$conflicts} changes made offline need your decision. Review them before you end the session.",
        };
    }

    /**
     * @return array{key: string, ok: bool, blocks: bool, can_skip: bool, message: string}
     */
    private function item(string $key, bool $isOk, string $good, string $bad, bool $canSkip = false): array
    {
        return ['key' => $key, 'ok' => $isOk, 'blocks' => ! $isOk, 'can_skip' => $canSkip, 'message' => $isOk ? $good : $bad];
    }
}
