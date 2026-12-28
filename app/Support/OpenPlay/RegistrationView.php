<?php

namespace App\Support\OpenPlay;

use App\Enums\MatchLifecycleStatus;
use App\Models\OpenPlayFeePayment;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\PlayerStatistic;
use App\Models\User;
use App\Services\OpenPlay\Registrations;
use App\Services\OpenPlay\SessionFees;
use App\Support\Compat\Contract;
use Illuminate\Support\Collection;

/**
 * Registration, payment and attendance as three separate answers. A player can be
 * confirmed and unpaid, or paid and not here.
 */
class RegistrationView
{
    /** @return 'requested'|'waitlisted'|'offered'|'approved'|'confirmed'|'declined'|'cancelled' */
    public static function registration(OpenPlaySession $session, OpenPlayParticipant $participant): string
    {
        return match (true) {
            in_array($participant->status, ['requested', 'declined', 'cancelled'], true) => $participant->status,
            $participant->hasOffer() => 'offered',
            $participant->status === 'waitlisted' => 'waitlisted',
            // With a time limit on the fee, a spot is only theirs once it's paid.
            JoinRules::of($session)->paymentHours !== null
                && $participant->status === 'registered'
                && in_array(Contract::participantFeeStatus($session, $participant), ['unpaid', 'pending'], true) => 'approved',
            default => 'confirmed',
        };
    }

    /** @return 'not_required'|'unpaid'|'pending_verification'|'verified'|'rejected'|'refunded' */
    public static function payment(OpenPlaySession $session, OpenPlayParticipant $participant): string
    {
        return match (Contract::participantFeeStatus($session, $participant)) {
            'free' => 'not_required',
            'pending' => 'pending_verification',
            'paid' => 'verified',
            'refunded' => 'refunded',
            default => self::latest($session, $participant)?->status === 'rejected' ? 'rejected' : 'unpaid',
        };
    }

    /** @return 'not_checked_in'|'checked_in'|'no_show'|'withdrawn'|null Null while they have no spot. */
    public static function attendance(OpenPlayParticipant $participant): ?string
    {
        return match ($participant->status) {
            'registered' => 'not_checked_in',
            'checked_in', 'completed' => 'checked_in',
            'no_show' => 'no_show',
            'cancelled' => 'withdrawn',
            default => null,
        };
    }

    /**
     * How a player may join, for the session's page.
     *
     * @return array<string, mixed>
     */
    public static function joining(OpenPlaySession $session, ?int $viewerId): array
    {
        $service = app(Registrations::class);
        $candidate = $service->candidate($viewerId === null ? null : User::query()->find($viewerId));

        return [
            'join_as' => $service->outcome($session, $candidate),
            'join_refusal' => $viewerId === null ? null : $service->levelRefusal($session, $candidate),
        ];
    }

    /** @return array<string, mixed> What the player sees about their own spot, or their guest's. */
    public static function own(OpenPlaySession $session, OpenPlayParticipant $participant): array
    {
        $latest = self::latest($session, $participant);

        return [
            'registration_status' => self::registration($session, $participant),
            'payment_status' => self::payment($session, $participant),
            'fee_paid' => Contract::money(Contract::participantFeePaid($session, $participant)),
            'offer_expires_at' => $participant->offer_expires_at?->toIso8601String(),
            'payment_due_at' => $participant->payment_due_at?->toIso8601String(),
            'decision_reason' => $participant->decision_reason,
            'payment_rejection_reason' => $latest?->status === 'rejected' ? $latest->rejection_reason : null,
        ];
    }

    /** @return list<array<string, mixed>> The guests someone brought. */
    public static function guestsOf(OpenPlaySession $session, int $userId): array
    {
        return $session->participants
            ->filter(fn (OpenPlayParticipant $p): bool => $p->isGuest() && (int) $p->invited_by === $userId && ! in_array($p->status, OpenPlayParticipant::OUT, true))
            ->map(fn (OpenPlayParticipant $guest): array => [
                'id' => (string) $guest->id,
                'name' => (string) $guest->user?->name,
                'status' => $guest->status,
                'waitlist_position' => $guest->waitlist_position,
                'fee_due' => Contract::money($guest->fee_due),
                'fee_status' => Contract::participantFeeStatus($session, $guest),
                ...self::own($session, $guest),
            ])
            ->values()
            ->all();
    }

    /**
     * What the host sees about each player besides their name and fee.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function details(OpenPlaySession $session): array
    {
        $rows = $session->participants;
        $names = User::query()->whereKey($rows->pluck('invited_by')->filter()->unique())->get(['id', 'name'])->pluck('name', 'id');
        $ratings = PlayerStatistic::query()->whereIn('user_id', $rows->pluck('user_id')->filter())->get()->keyBy('user_id');
        $format = ($session->play_mode ?? 'doubles') === 'singles' ? 'singles' : 'doubles';
        $courts = self::courtsOf($session);

        return $rows->mapWithKeys(function (OpenPlayParticipant $p) use ($session, $names, $ratings, $format, $courts): array {
            $rating = $p->user_id === null ? null : $ratings->get($p->user_id);
            $latest = self::latest($session, $p);

            return [(int) $p->id => [
                'is_guest' => $p->isGuest(),
                'invited_by' => $p->invited_by === null ? null : $names->get($p->invited_by),
                'substitute_for' => $p->substitute_for_id === null ? null : $session->participants->firstWhere('id', $p->substitute_for_id)?->user?->name,
                'registration_status' => self::registration($session, $p),
                'payment_status' => self::payment($session, $p),
                'attendance_status' => self::attendance($p),
                'declared_level' => $p->isGuest() ? $p->event_level : $p->user?->playerProfile?->skill_level,
                // Rated from results, once there are any in this session's format.
                'rating' => $rating === null || (int) $rating->{"{$format}_matches"} === 0
                    ? null
                    : round((float) ($rating->{"{$format}_rating"} ?? $rating->current_rating), 2),
                'dupr_id' => $p->user?->playerProfile?->dupr_id,
                'court_name' => $courts->get((int) $p->id),
                'requested_at' => $p->requested_at?->toIso8601String(),
                'offer_expires_at' => $p->offer_expires_at?->toIso8601String(),
                'payment_due_at' => $p->payment_due_at?->toIso8601String(),
                'decision_reason' => $p->decision_reason,
                'payment_method_label' => $latest === null ? null : SessionFees::methodName((string) $latest->method),
            ]];
        })->all();
    }

    private static function latest(OpenPlaySession $session, OpenPlayParticipant $participant): ?OpenPlayFeePayment
    {
        return $session->feePayments
            ->where('kind', 'session_fee')
            ->where('open_play_participant_id', $participant->id)
            ->sortByDesc('id')
            ->first();
    }

    /** @return Collection<int, string> The court each player is on or called to, by participant id. */
    private static function courtsOf(OpenPlaySession $session): Collection
    {
        return OpenPlayMatch::query()
            ->with('court:id,name')
            ->where('open_play_session_id', $session->id)
            ->whereNotNull('court_id')
            ->whereNotIn('status', [
                MatchLifecycleStatus::Completed->value,
                MatchLifecycleStatus::Cancelled->value,
                MatchLifecycleStatus::Voided->value,
            ])
            ->get()
            ->flatMap(fn (OpenPlayMatch $match): array => array_map(fn ($id): array => [(int) $id, (string) $match->court?->name], $match->allPlayerIds()))
            ->mapWithKeys(fn (array $pair): array => [$pair[0] => $pair[1]]);
    }
}
