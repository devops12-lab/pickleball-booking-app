<?php

namespace App\Support\OpenPlay;

use App\Enums\CourtAllocationStatus;
use App\Models\OpenPlayCourtAllocation;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\OpenPlayTeamMember;
use App\Services\OrganizerCourtBookings;
use App\Support\Compat\Contract;

/**
 * What the host should know before starting a session. Only missing courts stop it;
 * everything else is theirs to decide, as it always was.
 */
class StartChecks
{
    /** @return list<array{key: string, level: 'blocker'|'warning', message: string}> */
    public static function of(OpenPlaySession $session): array
    {
        if ($session->status->isActive() || $session->status->isTerminal()) {
            return [];
        }

        $people = $session->participants;
        $seated = $people->whereIn('status', ['registered', 'checked_in']);
        $here = $seated->where('status', 'checked_in');
        $perMatch = ($session->play_mode ?? 'doubles') === 'singles' ? 2 : 4;
        $checks = [];
        $add = function (string $key, string $message, string $level = 'warning') use (&$checks): void {
            $checks[] = ['key' => $key, 'level' => $level, 'message' => $message];
        };
        $players = fn (int $count): string => $count === 1 ? '1 player' : "{$count} players";

        if (app(OrganizerCourtBookings::class)->isMissingCourts($session)) {
            $add('courts', app(OrganizerCourtBookings::class)->missingMessage($session), 'blocker');
        } elseif (self::courtsAreClosed($session)) {
            $add('courts', 'Every court is closed for this session. Open one before you start.');
        }

        if ($session->min_participants !== null && $here->count() < (int) $session->min_participants) {
            $add('minimum', "You planned for at least {$session->min_participants} players. {$players($here->count())} checked in so far.");
        } elseif ($here->count() < $perMatch) {
            $add('minimum', "A match needs {$perMatch} players. {$players($here->count())} checked in so far.");
        }

        if (($absent = $seated->count() - $here->count()) > 0) {
            $add('attendance', $absent === 1 ? "1 player hasn't checked in. They join the line when they do." : "{$absent} players haven't checked in. They join the line when they do.");
        }

        $owing = $seated->filter(fn (OpenPlayParticipant $p): bool => in_array(Contract::participantFeeStatus($session, $p), ['unpaid', 'pending'], true))->count();

        if ($owing > 0) {
            $add('payment', $owing === 1 ? "1 player's fee isn't settled yet." : "{$owing} players' fees aren't settled yet.");
        }

        if (($asking = $people->where('status', 'requested')->count()) > 0) {
            $add('requests', $asking === 1 ? '1 request is waiting for your answer.' : "{$asking} requests are waiting for your answer.");
        }

        if ($session->groups()->exists() && ($unplaced = $seated->whereNull('open_play_group_id')->count()) > 0) {
            $add('eligibility', $unplaced === 1 ? "1 player has no group yet, so they won't be matched." : "{$unplaced} players have no group yet, so they won't be matched.");
        }

        if ($session->team_mode === 'fixed_partners' && $perMatch === 4) {
            $paired = OpenPlayTeamMember::query()->whereIn('open_play_participant_id', $seated->pluck('id'))->count();

            if ($seated->count() > $paired) {
                $add('format', $players($seated->count() - $paired).' without a partner. This session plays with fixed partners.');
            }
        }

        return $checks;
    }

    private static function courtsAreClosed(OpenPlaySession $session): bool
    {
        $closed = OpenPlayCourtAllocation::query()
            ->where('open_play_session_id', $session->id)
            ->whereIn('status', CourtAllocationStatus::heldValues())
            ->count();

        return $closed > 0 && $closed >= max(1, $session->courts->count());
    }
}
