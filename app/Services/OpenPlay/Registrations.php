<?php

namespace App\Services\OpenPlay;

use App\Enums\ParticipantState;
use App\Models\OpenPlayFeePayment;
use App\Models\OpenPlayGroup;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\OpenPlayTeamMember;
use App\Models\User;
use App\Services\AuditLogService;
use App\Support\Compat\NotificationService;
use App\Support\OpenPlay\JoinRules;
use App\Support\OpenPlay\RetriesTransactions;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Who gets a spot in a session: asking, approval, the waitlist, guests and spots
 * that lapse. Every change happens under a lock on the session, so two people
 * can never take the same spot and nobody is moved up twice.
 */
class Registrations
{
    use RetriesTransactions;

    public function __construct(
        private readonly SkillGroups $skillGroups,
        private readonly AuditLogService $auditLog,
    ) {}

    /**
     * Put someone on the session's list: a request, a spot or the waitlist.
     *
     * `requires` refuses instead of saving when they would land somewhere else, for
     * callers that already told the player what they get.
     *
     * @param  array{is_member?: bool, fee?: float|null, group_id?: int|null, by_host?: bool, requires?: 'spot'|'waitlist'|null}  $options
     *
     * @throws RuntimeException When they're already on the list or `requires` can't be met.
     */
    public function join(OpenPlaySession $session, User $user, array $options = []): OpenPlayParticipant
    {
        return $this->locked($session, function (OpenPlaySession $locked) use ($user, $options): OpenPlayParticipant {
            // A player has one row per session, so someone who left comes back to it.
            $previous = $locked->participants()->where('user_id', $user->id)->first();
            $isHost = (bool) ($options['by_host'] ?? false);

            if ($previous !== null && $previous->status !== 'cancelled' && ! ($isHost && $previous->status === 'declined')) {
                throw new RuntimeException(self::alreadyThere($previous));
            }

            return $this->add($locked, $previous ?? new OpenPlayParticipant(['user_id' => $user->id]), $options);
        });
    }

    /**
     * A guest has no account. Whoever brings them hears about their spot and pays for it.
     *
     * @param  array{level?: string|null, group_id?: int|null, by_host?: bool}  $options
     */
    public function addGuest(OpenPlaySession $session, string $name, ?User $inviter, array $options = []): OpenPlayParticipant
    {
        return $this->locked($session, function (OpenPlaySession $locked) use ($name, $inviter, $options): OpenPlayParticipant {
            $isHost = (bool) ($options['by_host'] ?? false);

            if (! $isHost) {
                $allowed = JoinRules::of($locked)->guestsPerPlayer;
                $host = $inviter === null ? null : $locked->participants()->where('user_id', $inviter->id)->first();

                if ($host === null || ! in_array($host->status, ['registered', 'checked_in', 'waitlisted', 'requested'], true)) {
                    throw new RuntimeException('Join the session first, then add your guest.');
                }

                if ($this->guestsOf($locked, (int) $inviter->id)->count() >= $allowed) {
                    throw new RuntimeException($allowed === 0
                        ? "This session doesn't take guests."
                        : "You can bring {$allowed} ".($allowed === 1 ? 'guest' : 'guests').' to this session.');
                }
            }

            return $this->add($locked, new OpenPlayParticipant([
                'guest_name' => $name,
                'invited_by' => $isHost ? null : $inviter?->id,
                'event_level' => $options['level'] ?? null,
            ]), $options);
        });
    }

    /** Give someone who asked a spot, or their place on the waitlist when it's full. */
    public function approve(OpenPlaySession $session, OpenPlayParticipant $participant, User $actor): OpenPlayParticipant
    {
        return $this->locked($session, function (OpenPlaySession $locked) use ($participant, $actor): OpenPlayParticipant {
            $row = $this->row($locked, $participant);

            if (! in_array($row->status, ['requested', 'declined'], true)) {
                throw new RuntimeException('This player has no request waiting for an answer.');
            }

            $old = $row->status;
            $row->fill(['decided_at' => now(), 'decided_by' => $actor->id, 'decision_reason' => null]);

            if ($this->hasRoomFor($locked, $row)) {
                $this->seat($locked, $row, 'registration_approved', "You're in", "The host approved you for {$locked->title}.");
            } else {
                $row->fill([
                    'status' => 'waitlisted',
                    'participant_state' => ParticipantState::Waitlisted->value,
                    'waitlist_position' => $this->lastPosition($locked) + 1,
                ])->save();
                $this->tell($row, 'registration_approved', 'Request approved', "The host approved you for {$locked->title}. It's full right now, so you're number {$row->waitlist_position} on the waitlist.");
            }

            $this->audit('approved', $locked, $row, $actor, ['status' => $old], ['status' => $row->status]);

            return $row;
        });
    }

    public function decline(OpenPlaySession $session, OpenPlayParticipant $participant, User $actor, ?string $reason): void
    {
        $this->locked($session, function (OpenPlaySession $locked) use ($participant, $actor, $reason): void {
            $row = $this->row($locked, $participant);

            if (! in_array($row->status, ['requested', 'waitlisted'], true)) {
                throw new RuntimeException('This player has no request waiting for an answer.');
            }

            $old = $row->status;
            $this->release($row, 'declined', $reason, $actor);
            $this->tell($row, 'registration_declined', 'Request declined', "The host didn't approve your spot in {$locked->title}.".($reason === null ? '' : " Reason: {$reason}"));
            $this->audit('declined', $locked, $row, $actor, ['status' => $old], ['reason' => $reason]);
            $this->fill($locked);
        });
    }

    /**
     * Take someone off the list and move the waitlist up. Guests they brought who
     * haven't arrived leave with them.
     */
    public function leave(OpenPlaySession $session, OpenPlayParticipant $participant, ?User $actor, ?string $reason = null): void
    {
        $this->locked($session, function (OpenPlaySession $locked) use ($participant, $actor, $reason): void {
            $row = $this->row($locked, $participant);

            if (in_array($row->status, OpenPlayParticipant::OUT, true)) {
                throw new RuntimeException('This player already left the session.');
            }

            $this->release($row, 'cancelled', $reason, $actor);
            $this->releaseGuests($locked, $row, $actor);
            $locked->increment('queue_version');
            $this->fill($locked);
        });
    }

    /** What follows when the queue already took a player out: their guests leave and the waitlist moves up. */
    public function afterLeaving(OpenPlaySession $session, OpenPlayParticipant $participant, ?User $actor): void
    {
        $this->locked($session, function (OpenPlaySession $locked) use ($participant, $actor): void {
            $row = $this->row($locked, $participant);
            $row->update(['waitlist_position' => null, 'offered_at' => null, 'offer_expires_at' => null, 'payment_due_at' => null]);
            $this->releaseGuests($locked, $row, $actor);
            $this->fill($locked);
        });
    }

    /**
     * Give the open spots to the next people waiting, the way the host set it up.
     * Someone whose group has no room is passed over and keeps their place.
     *
     * @return Collection<int, OpenPlayParticipant> Who was given a spot or an offer.
     */
    public function moveUp(OpenPlaySession $session): Collection
    {
        return $this->locked($session, fn (OpenPlaySession $locked): Collection => $this->fill($locked));
    }

    /** The host gives a waiting player the open spot now, whatever their place in line. */
    public function promote(OpenPlaySession $session, OpenPlayParticipant $participant, User $actor): OpenPlayParticipant
    {
        return $this->locked($session, function (OpenPlaySession $locked) use ($participant, $actor): OpenPlayParticipant {
            $row = $this->waiting($locked, $participant);
            $position = $row->waitlist_position;

            if (! $row->hasOffer() && $this->openSpots($locked) < 1) {
                throw new RuntimeException('The session is full. Raise the number of players first.');
            }

            $this->seat($locked, $row, 'waitlist_promoted', "You're in", "The host gave you a spot in {$locked->title}.");
            $this->audit('promoted', $locked, $row, $actor, ['waitlist_position' => $position], ['status' => 'registered']);

            return $row;
        });
    }

    /** The host holds an open spot for a waiting player until they answer. */
    public function offer(OpenPlaySession $session, OpenPlayParticipant $participant, User $actor): OpenPlayParticipant
    {
        return $this->locked($session, function (OpenPlaySession $locked) use ($participant, $actor): OpenPlayParticipant {
            $row = $this->waiting($locked, $participant);

            if ($row->hasOffer()) {
                throw new RuntimeException('This player already has an offer waiting for their answer.');
            }

            if ($this->openSpots($locked) < 1) {
                throw new RuntimeException('The session is full. Raise the number of players first.');
            }

            $this->hold($locked, $row);
            $this->audit('offered', $locked, $row, $actor, [], ['expires_at' => $row->offer_expires_at?->toIso8601String()]);

            return $row;
        });
    }

    /** The player takes the spot held for them. */
    public function accept(OpenPlaySession $session, OpenPlayParticipant $participant, User $actor): OpenPlayParticipant
    {
        $isLapsed = false;

        $row = $this->locked($session, function (OpenPlaySession $locked) use ($participant, $actor, &$isLapsed): OpenPlayParticipant {
            $row = $this->row($locked, $participant);
            // The spot already went to the next player. Saved, so it isn't undone by an error.
            $isLapsed = ! $row->hasOffer();

            if (! $isLapsed) {
                $this->seat($locked, $row);
                $this->audit('offer_accepted', $locked, $row, $actor, [], ['status' => 'registered']);
            }

            return $row;
        });

        if ($isLapsed) {
            throw new RuntimeException($row->status === 'registered'
                ? 'You already have a spot in this session.'
                : 'This spot is no longer held for you.');
        }

        return $row;
    }

    /** Change someone's place in line. */
    public function reorder(OpenPlaySession $session, OpenPlayParticipant $participant, int $position, User $actor): void
    {
        $this->locked($session, function (OpenPlaySession $locked) use ($participant, $position, $actor): void {
            $row = $this->waiting($locked, $participant);
            $old = $row->waitlist_position;
            $line = $this->line($locked)->reject(fn (OpenPlayParticipant $p): bool => $p->is($row))->values();
            $line->splice(max(0, $position - 1), 0, [$row]);
            $this->number($line);
            $this->audit('reordered', $locked, $row, $actor, ['waitlist_position' => $old], ['waitlist_position' => $row->refresh()->waitlist_position]);
        });
    }

    /**
     * Someone else plays in this player's spot: same group and partner, but their own
     * fee. What the first player paid stays on record, to refund if the host wants.
     *
     * @param  array{user?: User|null, is_member?: bool, guest_name?: string|null, level?: string|null}  $substitute
     */
    public function replace(OpenPlaySession $session, OpenPlayParticipant $participant, array $substitute, User $actor): OpenPlayParticipant
    {
        return $this->locked($session, function (OpenPlaySession $locked) use ($participant, $substitute, $actor): OpenPlayParticipant {
            $row = $this->row($locked, $participant);

            if (! in_array($row->status, ['registered', 'checked_in'], true)) {
                throw new RuntimeException('Only someone with a spot can be replaced.');
            }

            if ($row->participant_state->isInMatchCycle()) {
                throw new RuntimeException('This player is in a match. Finish or cancel it before replacing them.');
            }

            $user = $substitute['user'] ?? null;
            $new = $user === null ? null : $locked->participants()->where('user_id', $user->id)->first();

            if ($new !== null && ! in_array($new->status, [...OpenPlayParticipant::OUT, 'waitlisted', 'requested'], true)) {
                throw new RuntimeException("{$user->name} already has a spot in this session.");
            }

            $new ??= new OpenPlayParticipant($user === null
                ? ['guest_name' => $substitute['guest_name'] ?? 'Guest', 'event_level' => $substitute['level'] ?? null]
                : ['user_id' => $user->id]);

            $this->reset($locked, $new, (bool) ($substitute['is_member'] ?? false));
            $new->fill([
                'open_play_group_id' => $row->open_play_group_id,
                // The host chose who plays here, so their group is the host's choice too.
                'group_source' => $row->open_play_group_id === null ? null : 'host',
                'substitute_for_id' => $row->id,
            ])->save();

            OpenPlayTeamMember::query()->where('open_play_participant_id', $row->id)->update(['open_play_participant_id' => $new->id]);
            $this->release($row, 'cancelled', 'Replaced by another player.', $actor);
            $this->number($this->line($locked));
            $locked->increment('queue_version');
            $this->tell($row, 'registration_replaced', 'Your spot was given away', "The host gave your spot in {$locked->title} to another player.");
            $this->tell($new, 'registration_approved', "You're in", "The host added you to {$locked->title}.".$this->feeNote($new));
            $this->audit('replaced', $locked, $new, $actor, ['participant_id' => $row->id], ['participant_id' => $new->id]);

            return $new;
        });
    }

    /** Give up offers nobody answered and spots nobody paid for, then move the waitlist up. */
    public function releaseLapsed(OpenPlaySession $session): void
    {
        $this->locked($session, function (OpenPlaySession $locked): void {
            $this->releaseUnpaid($locked);
            $this->fill($locked);
        });
    }

    /** @return Collection<int, int> Sessions with an offer or a payment that ran out. */
    public function sessionsWithLapses(): Collection
    {
        return OpenPlayParticipant::query()
            ->where(fn ($query) => $query
                ->where(fn ($offer) => $offer->where('status', 'waitlisted')->where('offer_expires_at', '<=', now()))
                ->orWhere(fn ($unpaid) => $this->unpaid($unpaid)))
            ->distinct()
            ->pluck('open_play_session_id')
            ->map(fn ($id): int => (int) $id);
    }

    /** A new time limit after a payment was turned down. */
    public function restartPaymentClock(OpenPlaySession $session, OpenPlayParticipant $participant): void
    {
        $participant->update(['payment_due_at' => JoinRules::of($session)->paymentDue($session, (float) $participant->fee_due)]);
    }

    /** Spots nobody has and nobody is being offered. */
    public function openSpots(OpenPlaySession $session): int
    {
        return $session->max_participants === null
            ? PHP_INT_MAX
            : max(0, (int) $session->max_participants - $this->takenSpots($session));
    }

    public function takenSpots(OpenPlaySession $session): int
    {
        return $session->participants()->where(fn ($query) => $query
            ->whereIn('status', OpenPlayParticipant::SEATED)
            ->orWhere(fn ($held) => $held->where('status', 'waitlisted')->whereNotNull('offer_expires_at')))
            ->count();
    }

    /** Someone who isn't on the list yet, to check what joining would give them. */
    public function candidate(?User $user, ?int $groupId = null): OpenPlayParticipant
    {
        $candidate = new OpenPlayParticipant(['user_id' => $user?->id, 'preferred_group_id' => $groupId]);

        return $candidate->setRelation('user', $user?->loadMissing('playerProfile'));
    }

    /**
     * Why this player can't join the way they asked, as a field and its message.
     *
     * @return array{0: string, 1: string}|null
     */
    public function joinProblem(OpenPlaySession $session, OpenPlayParticipant $candidate): ?array
    {
        if (($refusal = $this->levelRefusal($session, $candidate)) !== null) {
            return ['skill_level', $refusal];
        }

        $wanted = $candidate->preferred_group_id;
        $choices = $wanted === null ? null : $this->groupChoices($session, $candidate);

        return $choices === null || in_array((int) $wanted, [...$choices['open'], ...$choices['full']], true)
            ? null
            : ['preferred_group_id', "You can't choose that group. Pick another, or let the host place you."];
    }

    /**
     * What joining gives this player right now.
     *
     * @return 'request'|'spot'|'waitlist'
     */
    public function outcome(OpenPlaySession $session, OpenPlayParticipant $candidate): string
    {
        return match (true) {
            JoinRules::of($session)->needsApproval() => 'request',
            $this->hasRoomFor($session, $candidate) && ! $this->isBehindOthers($session, $candidate) => 'spot',
            default => 'waitlist',
        };
    }

    /**
     * The groups that would take this player, and which of them are full.
     *
     * @return array{open: list<int>, full: list<int>}
     */
    public function groupChoices(OpenPlaySession $session, OpenPlayParticipant $candidate): array
    {
        $groups = $this->skillGroups->of($session);
        $load = $groups->isEmpty() ? [] : $this->groupLoad($session);
        [$full, $open] = $groups
            ->filter(fn (OpenPlayGroup $group): bool => $this->skillGroups->whyNot($session, $group, $candidate, []) === null)
            ->partition(fn (OpenPlayGroup $group): bool => $this->isFull($group, $load));
        $ids = fn (Collection $some): array => $some->map(fn (OpenPlayGroup $group): int => (int) $group->id)->values()->all();

        return ['open' => $ids($open), 'full' => $ids($full)];
    }

    /** Why the player's level keeps them out, when the host only takes matching levels. */
    public function levelRefusal(OpenPlaySession $session, OpenPlayParticipant $candidate): ?string
    {
        if (! JoinRules::of($session)->levelsOnly) {
            return null;
        }

        $level = SkillGroups::level($candidate);
        $wanted = $session->skill_level;
        $isLimited = in_array($wanted, SkillGroups::LEVELS, true);
        $groups = $this->skillGroups->of($session);
        $who = $candidate->isGuest() ? 'your guest' : 'you';

        if ($level === null && ($isLimited || $groups->contains(fn (OpenPlayGroup $group): bool => $group->levels !== null))) {
            return $candidate->isGuest()
                ? "Choose your guest's skill level. This session only takes some levels."
                : 'Set your skill level in your profile first. This session only takes some levels.';
        }

        if ($isLimited && $level !== $wanted) {
            return "This session is for {$wanted} players only.";
        }

        return $groups->isNotEmpty() && $this->groupChoices($session, $candidate) === ['open' => [], 'full' => []]
            ? "No group in this session fits {$who}. Ask the host."
            : null;
    }

    // ─── Under the session lock ─────────────────────────────────────────────────

    /**
     * @template T
     *
     * @param  callable(OpenPlaySession): T  $change
     * @return T
     */
    private function locked(OpenPlaySession $session, callable $change): mixed
    {
        return $this->transaction(function () use ($session, $change): mixed {
            $locked = OpenPlaySession::query()->lockForUpdate()->findOrFail($session->id);
            $hasLapsed = $this->releaseOffers($locked);
            $result = $change($locked);

            if ($hasLapsed) {
                $this->fill($locked);
            }

            return $result;
        });
    }

    /** @param  array<string, mixed>  $options */
    private function add(OpenPlaySession $session, OpenPlayParticipant $row, array $options): OpenPlayParticipant
    {
        $isHost = (bool) ($options['by_host'] ?? false);
        $this->reset($session, $row, (bool) ($options['is_member'] ?? false), $options['fee'] ?? null);
        $row->preferred_group_id = $options['group_id'] ?? null;
        $row->loadMissing('user.playerProfile');

        if ($isHost && $this->openSpots($session) < 1) {
            throw new RuntimeException('The session is full. Raise the capacity first.');
        }

        $outcome = $isHost ? 'spot' : $this->outcome($session, $row);

        // A request is neither, and callers of `requires` handle it before paying.
        if ($outcome !== 'request' && ($options['requires'] ?? $outcome) !== $outcome) {
            throw new RuntimeException($outcome === 'waitlist'
                ? 'This session is full. Join the waitlist to get the next open spot.'
                : 'There are open spots. Register instead.');
        }

        if ($outcome === 'request') {
            $row->fill(['status' => 'requested', 'participant_state' => ParticipantState::Requested->value, 'requested_at' => now(), 'payment_due_at' => null]);
        } elseif ($outcome === 'waitlist') {
            $row->fill([
                'status' => 'waitlisted',
                'participant_state' => ParticipantState::Waitlisted->value,
                'waitlist_position' => $this->lastPosition($session) + 1,
                'payment_due_at' => null,
            ]);
        }

        $row->save();
        $this->skillGroups->settle($session);

        if ($outcome === 'request') {
            NotificationService::notify(
                $session->host_id === null ? null : (int) $session->host_id,
                'clubs',
                'open_play_request',
                "Someone wants to join {$session->title}",
                ($row->user?->name ?? 'A player').' asked for a spot. Approve or decline it.',
                $session->publicPath(),
            );
        }

        return $row;
    }

    /** A row as a new registration has it: a spot, and nothing left from an earlier one. */
    private function reset(OpenPlaySession $session, OpenPlayParticipant $row, bool $isMember, ?float $fee = null): void
    {
        $fee ??= (float) ($isMember ? $session->member_fee : $session->fee);

        $row->fill([
            'open_play_session_id' => $session->id,
            'status' => 'registered',
            'participant_state' => ParticipantState::Registered->value,
            'check_in_status' => 'registered',
            'is_member' => $isMember,
            'fee_due' => $fee,
            'fee_status' => $fee > 0 ? 'unpaid' : 'free',
            'waitlist_position' => null,
            'checked_in_at' => null,
            'queue_state' => null,
            'queue_position' => null,
            'queue_since' => null,
            'preferred_group_id' => null,
            'open_play_group_id' => null,
            'group_source' => null,
            'substitute_for_id' => null,
            'requested_at' => null,
            'decided_at' => null,
            'decided_by' => null,
            'decision_reason' => null,
            'offered_at' => null,
            'offer_expires_at' => null,
            'payment_due_at' => JoinRules::of($session)->paymentDue($session, $fee),
        ]);
    }

    /** Move a waiting player into a spot. */
    private function seat(OpenPlaySession $session, OpenPlayParticipant $row, ?string $type = null, string $title = '', string $body = ''): void
    {
        // Older waitlist rows were saved without their fee.
        $fee = (float) $row->fee_due > 0 ? (float) $row->fee_due : (float) ($row->is_member ? $session->member_fee : $session->fee);

        $row->fill([
            'status' => 'registered',
            'participant_state' => ParticipantState::Registered->value,
            'waitlist_position' => null,
            'offered_at' => null,
            'offer_expires_at' => null,
            'fee_due' => $fee,
            'fee_status' => $fee > 0 ? 'unpaid' : 'free',
            'payment_due_at' => JoinRules::of($session)->paymentDue($session, $fee),
        ])->save();

        $this->number($this->line($session));
        $this->skillGroups->settle($session);

        if ($type !== null) {
            $this->tell($row, $type, $title, $body.$this->feeNote($row));
        }
    }

    /** @return Collection<int, OpenPlayParticipant> */
    private function fill(OpenPlaySession $session): Collection
    {
        $rules = JoinRules::of($session);
        $moved = collect();

        if (! $session->status->isTerminal() && $rules->waitlist !== 'manual') {
            while (($next = $this->next($session)) !== null) {
                $rules->waitlist === 'offer'
                    ? $this->hold($session, $next)
                    : $this->seat($session, $next, 'waitlist_promoted', "You're in", "A spot opened in {$session->title}. You're registered.");
                $moved->push($next);
            }
        }

        $this->number($this->line($session));

        return $moved;
    }

    /** The first person in line who fits an open spot. */
    private function next(OpenPlaySession $session): ?OpenPlayParticipant
    {
        return $this->openSpots($session) < 1
            ? null
            : $this->line($session)->first(fn (OpenPlayParticipant $p): bool => ! $p->hasOffer() && $this->hasGroupRoom($session, $p));
    }

    private function hold(OpenPlaySession $session, OpenPlayParticipant $row): void
    {
        $row->update(['offered_at' => now(), 'offer_expires_at' => now()->addMinutes(JoinRules::of($session)->offerMinutes)]);
        $this->tell($row, 'waitlist_offer', 'A spot opened for you', "A spot opened in {$session->title}. It's held for you until {$this->clock($session, $row->offer_expires_at)}. Take it before then, or it goes to the next player.");
    }

    private function releaseOffers(OpenPlaySession $session): bool
    {
        return $session->participants()->where('status', 'waitlisted')->where('offer_expires_at', '<=', now())->get()
            ->each(function (OpenPlayParticipant $row) use ($session): void {
                $this->release($row, 'cancelled', 'The offer ran out before it was answered.', null);
                $this->tell($row, 'waitlist_offer_expired', 'Your offer ran out', "The spot in {$session->title} went to the next player. Join again if you still want to play.");
                $this->audit('offer_expired', $session, $row, null);
            })
            ->isNotEmpty();
    }

    private function releaseUnpaid(OpenPlaySession $session): void
    {
        $this->unpaid($session->participants()->getQuery())->get()
            ->each(function (OpenPlayParticipant $row) use ($session): void {
                // A guest may have left a moment ago, with the player who brought them.
                if ($row->refresh()->status !== 'registered') {
                    return;
                }

                $this->release($row, 'cancelled', "The fee wasn't paid in time.", null);
                $this->tell($row, 'registration_unpaid', 'Your spot was released', "The fee for {$session->title} wasn't paid in time, so your spot is open again.");
                $this->releaseGuests($session, $row, null);
                $this->audit('unpaid_released', $session, $row, null);
            });
    }

    /**
     * Spots past their time limit with no money in and no receipt waiting for the host.
     * Once a session starts, the host settles unpaid fees at the venue.
     */
    private function unpaid(Builder $query): Builder
    {
        return $query
            ->where('status', 'registered')
            ->where('payment_due_at', '<=', now())
            ->whereHas('session', fn ($session) => $session->where('starts_at', '>', now()))
            ->whereNotExists(fn ($paid) => $paid->select(DB::raw(1))
                ->from((new OpenPlayFeePayment)->getTable())
                ->whereColumn('open_play_participant_id', 'open_play_participants.id')
                ->where('kind', 'session_fee')
                ->whereIn('status', ['pending', 'confirmed']));
    }

    private function releaseGuests(OpenPlaySession $session, OpenPlayParticipant $row, ?User $actor): void
    {
        if ($row->user_id === null) {
            return;
        }

        $this->guestsOf($session, (int) $row->user_id)
            ->whereIn('status', ['registered', 'waitlisted', 'requested'])
            ->each(fn (OpenPlayParticipant $guest) => $this->release($guest, 'cancelled', 'The player who brought them left.', $actor));
    }

    private function release(OpenPlayParticipant $row, string $status, ?string $reason, ?User $actor): void
    {
        $row->fill([
            'status' => $status,
            'participant_state' => ParticipantState::Withdrawn->value,
            'waitlist_position' => null,
            'queue_state' => null,
            'queue_position' => null,
            'queue_since' => null,
            'offered_at' => null,
            'offer_expires_at' => null,
            'payment_due_at' => null,
            'decided_at' => now(),
            'decided_by' => $actor?->id,
            'decision_reason' => $reason,
        ])->save();
    }

    private function hasRoomFor(OpenPlaySession $session, OpenPlayParticipant $candidate): bool
    {
        return $this->openSpots($session) > 0 && $this->hasGroupRoom($session, $candidate);
    }

    /**
     * Someone who asked for a group waits for that one. Anyone else needs room in any
     * group that fits, and a player no group fits is the host's to place.
     */
    private function hasGroupRoom(OpenPlaySession $session, OpenPlayParticipant $candidate): bool
    {
        $choices = $this->groupChoices($session, $candidate);
        $wanted = $candidate->preferred_group_id === null ? null : (int) $candidate->preferred_group_id;

        return $wanted !== null && in_array($wanted, [...$choices['open'], ...$choices['full']], true)
            ? in_array($wanted, $choices['open'], true)
            : $choices['open'] !== [] || $choices['full'] === [];
    }

    /** An open spot goes to the people already waiting for one like it before anyone new. */
    private function isBehindOthers(OpenPlaySession $session, OpenPlayParticipant $candidate): bool
    {
        $waiting = $this->line($session)
            ->filter(fn (OpenPlayParticipant $p): bool => ! $p->hasOffer() && ! $p->is($candidate) && $this->hasGroupRoom($session, $p))
            ->count();

        return $waiting >= $this->openSpots($session);
    }

    /** @param  array<int, int>  $load */
    private function isFull(OpenPlayGroup $group, array $load): bool
    {
        return $group->max_players !== null && ($load[(int) $group->id] ?? 0) >= $group->max_players;
    }

    /**
     * Players per group, counting the group someone asked for until they're placed, and
     * spots on offer.
     *
     * @return array<int, int>
     */
    private function groupLoad(OpenPlaySession $session): array
    {
        return $session->participants()
            ->where(fn ($query) => $query
                ->whereIn('status', OpenPlayParticipant::SEATED)
                ->orWhere(fn ($held) => $held->where('status', 'waitlisted')->whereNotNull('offer_expires_at')))
            ->get(['id', 'open_play_group_id', 'preferred_group_id'])
            ->countBy(fn (OpenPlayParticipant $p): int => (int) ($p->open_play_group_id ?? $p->preferred_group_id))
            ->all();
    }

    /** @return Collection<int, OpenPlayParticipant> */
    private function line(OpenPlaySession $session): Collection
    {
        return $session->participants()
            ->where('status', 'waitlisted')
            ->with('user.playerProfile')
            ->orderBy('waitlist_position')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->toBase();
    }

    /** @param  Collection<int, OpenPlayParticipant>  $line */
    private function number(Collection $line): void
    {
        $line->values()->each(function (OpenPlayParticipant $row, int $index): void {
            if ($row->waitlist_position !== $index + 1) {
                $row->update(['waitlist_position' => $index + 1]);
            }
        });
    }

    private function lastPosition(OpenPlaySession $session): int
    {
        return (int) $session->participants()->where('status', 'waitlisted')->max('waitlist_position');
    }

    /** @return Collection<int, OpenPlayParticipant> */
    private function guestsOf(OpenPlaySession $session, int $userId): Collection
    {
        return $session->participants()
            ->whereNull('user_id')
            ->where('invited_by', $userId)
            ->whereNotIn('status', OpenPlayParticipant::OUT)
            ->get()
            ->toBase();
    }

    private function row(OpenPlaySession $session, OpenPlayParticipant $participant): OpenPlayParticipant
    {
        return $session->participants()->lockForUpdate()->find($participant->id)
            ?? throw new RuntimeException("That player isn't in this session. Refresh and try again.");
    }

    private function waiting(OpenPlaySession $session, OpenPlayParticipant $participant): OpenPlayParticipant
    {
        $row = $this->row($session, $participant);

        return $row->status === 'waitlisted' ? $row : throw new RuntimeException("This player isn't on the waitlist any more.");
    }

    public static function alreadyThere(OpenPlayParticipant $row): string
    {
        return match ($row->status) {
            'waitlisted' => "You're already on the waitlist (number {$row->waitlist_position}).",
            'requested' => 'Your request is waiting for the host.',
            'declined' => "The host didn't approve your request. Message them if you think that's a mistake.",
            default => "You're already registered for this session.",
        };
    }

    private function feeNote(OpenPlayParticipant $row): string
    {
        $fee = (float) $row->fee_due;

        return match (true) {
            $fee <= 0 => '',
            $row->payment_due_at !== null => ' Pay ₱'.number_format($fee, 2)." by {$this->clock($row->session, $row->payment_due_at)} to keep your spot.",
            default => ' Pay the fee when you check in.',
        };
    }

    private function clock(OpenPlaySession $session, CarbonInterface $time): string
    {
        return $time->copy()->setTimezone((string) ($session->tenant?->venueProfile?->timezone ?: 'Asia/Manila'))->format('M j, g:i A');
    }

    private function tell(OpenPlayParticipant $row, string $type, string $title, string $body): void
    {
        NotificationService::send(
            $row->contactId(),
            'clubs',
            $type,
            $row->isGuest() ? "{$title} (your guest {$row->guest_name})" : $title,
            $body,
            OpenPlaySession::publicPathFor($row->open_play_session_id),
        );
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    private function audit(string $action, OpenPlaySession $session, OpenPlayParticipant $row, ?User $actor, array $old = [], array $new = []): void
    {
        $this->auditLog->log("open_play.registration.{$action}", $row, (int) $session->tenant_id, $actor, $old, $new);
    }
}
