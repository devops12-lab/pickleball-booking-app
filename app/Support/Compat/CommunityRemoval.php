<?php

namespace App\Support\Compat;

use App\Models\Club;
use App\Models\ClubMembershipPayment;
use App\Models\OpenPlayFeePayment;
use App\Models\OpenPlayFeeRefund;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlayQueueGame;
use App\Models\OpenPlaySession;
use App\Models\Tournament;
use App\Models\TournamentFeePayment;
use Illuminate\Support\Facades\DB;

/**
 * Deleting a community club must not leave orphaned events behind. Open-play
 * sessions and tournaments point at their host with a plain `organizer_id` /
 * `host_id` (no foreign key), so they are removed here first; the club's own
 * members and plans follow through the database's cascades.
 *
 * A club that ever took money stays: deleting it would erase who paid what.
 */
class CommunityRemoval
{
    /**
     * Why the club can't be deleted, or null when it can.
     */
    public static function refusal(Club $club): ?string
    {
        $hasPayments = ClubMembershipPayment::query()->where('club_id', $club->id)->exists()
            || OpenPlayFeePayment::query()->where('beneficiary_type', 'community')->where('beneficiary_id', $club->id)->exists()
            || OpenPlayFeePayment::query()->whereHas('session', fn ($query) => $query
                ->where('organizer_type', 'community')
                ->where('organizer_id', $club->id))->exists()
            || TournamentFeePayment::query()->where('beneficiary_type', 'community')->where('beneficiary_id', $club->id)->exists();

        return $hasPayments
            ? "This club has payments on record, so it can't be deleted. Its payment history has to stay."
            : null;
    }

    /**
     * @return array{sessions: int, tournaments: int}
     */
    public static function purge(Club $club): array
    {
        return DB::transaction(function () use ($club): array {
            $sessionIds = OpenPlaySession::query()
                ->where('organizer_type', 'community')
                ->where('organizer_id', $club->id)
                ->pluck('id')
                ->all();

            $sessions = 0;
            $tournaments = 0;

            if ($sessionIds !== []) {
                $paymentIds = OpenPlayFeePayment::query()
                    ->whereIn('open_play_session_id', $sessionIds)
                    ->pluck('id')
                    ->all();

                if ($paymentIds !== []) {
                    OpenPlayFeeRefund::query()->whereIn('open_play_fee_payment_id', $paymentIds)->delete();
                }

                OpenPlayFeePayment::query()->whereIn('open_play_session_id', $sessionIds)->delete();
                OpenPlayQueueGame::query()->whereIn('open_play_session_id', $sessionIds)->delete();
                DB::table('open_play_session_courts')->whereIn('open_play_session_id', $sessionIds)->delete();
                OpenPlayParticipant::query()->whereIn('open_play_session_id', $sessionIds)->delete();

                $sessions = OpenPlaySession::query()->whereIn('id', $sessionIds)->delete();
            }

            $tournamentIds = Tournament::query()
                ->where('host_type', 'community')
                ->where('host_id', $club->id)
                ->pluck('id')
                ->all();

            if ($tournamentIds !== []) {
                DB::table('tournament_brackets')->whereIn('tournament_id', $tournamentIds)->delete();
                DB::table('tournament_matches')->whereIn('tournament_id', $tournamentIds)->delete();
                DB::table('tournament_participants')->whereIn('tournament_id', $tournamentIds)->delete();
                DB::table('tournament_categories')->whereIn('tournament_id', $tournamentIds)->delete();

                $tournaments = Tournament::query()->whereIn('id', $tournamentIds)->delete();
            }

            $memberIds = DB::table('club_members')->where('club_id', $club->id)->pluck('id')->all();

            DB::table('club_membership_payments')->where('club_id', $club->id)->delete();

            if ($memberIds !== []) {
                DB::table('club_member_events')->whereIn('club_member_id', $memberIds)->delete();
            }

            DB::table('club_members')->where('club_id', $club->id)->delete();
            DB::table('club_membership_plans')->where('club_id', $club->id)->delete();
            DB::table('club_invitations')->where('club_id', $club->id)->delete();

            $club->delete();

            return ['sessions' => $sessions, 'tournaments' => $tournaments];
        });
    }
}
