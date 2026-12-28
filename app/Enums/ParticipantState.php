<?php

namespace App\Enums;

enum ParticipantState: string
{
    case Requested = 'requested';
    case Registered = 'registered';
    case Waitlisted = 'waitlisted';
    case CheckedIn = 'checked_in';
    case Waiting = 'waiting';
    case Reserved = 'reserved';
    case Called = 'called';
    case OnCourt = 'on_court';
    case Playing = 'playing';
    case Resting = 'resting';
    case Unavailable = 'unavailable';
    case Withdrawn = 'withdrawn';
    case CheckedOut = 'checked_out';

    public function label(): string
    {
        return match ($this) {
            self::Requested => 'Requested',
            self::Registered => 'Registered',
            self::Waitlisted => 'Waitlisted',
            self::CheckedIn => 'Checked In',
            self::Waiting => 'Waiting',
            self::Reserved => 'Reserved',
            self::Called => 'Called',
            self::OnCourt => 'On Court',
            self::Playing => 'Playing',
            self::Resting => 'Resting',
            self::Unavailable => 'Unavailable',
            self::Withdrawn => 'Withdrawn',
            self::CheckedOut => 'Checked Out',
        };
    }

    /**
     * @return list<self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Requested => [self::Registered, self::Waitlisted, self::Withdrawn],
            self::Registered => [self::Waitlisted, self::CheckedIn, self::Withdrawn],
            self::Waitlisted => [self::Registered, self::CheckedIn, self::Withdrawn],
            self::CheckedIn => [self::Waiting, self::Registered, self::Withdrawn],
            self::Waiting => [self::Reserved, self::Resting, self::Unavailable, self::Withdrawn, self::Registered],
            self::Reserved => [self::Called, self::Waiting, self::Withdrawn],
            self::Called => [self::OnCourt, self::Waiting, self::Withdrawn],
            self::OnCourt => [self::Playing, self::Waiting],
            self::Playing => [self::Waiting, self::Resting, self::CheckedOut],
            self::Resting => [self::Waiting, self::Unavailable, self::Withdrawn, self::CheckedOut],
            self::Unavailable => [self::Waiting, self::Withdrawn, self::CheckedOut],
            self::Withdrawn => [self::CheckedOut],
            self::CheckedOut => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedTransitions(), true);
    }

    /**
     * Whether this participant is eligible to be selected for matchmaking.
     */
    public function isQueueEligible(): bool
    {
        return $this === self::Waiting;
    }

    /**
     * Whether this participant is currently in an active match cycle.
     */
    public function isInMatchCycle(): bool
    {
        return in_array($this, [self::Reserved, self::Called, self::OnCourt, self::Playing], true);
    }

    /**
     * Whether this participant is still present at the session.
     */
    public function isPresent(): bool
    {
        return ! in_array($this, [self::Requested, self::Registered, self::Waitlisted, self::Withdrawn, self::CheckedOut], true);
    }

    /**
     * Map to the legacy queue_state column value.
     */
    public function toLegacyQueueState(): ?string
    {
        return match ($this) {
            self::Waiting, self::Reserved, self::Called => 'waiting',
            self::OnCourt, self::Playing => 'playing',
            self::Resting => 'resting',
            default => null,
        };
    }

    /**
     * Map to the legacy status column value.
     */
    public function toLegacyStatus(): string
    {
        return match ($this) {
            self::Requested => 'requested',
            self::Registered, self::Waitlisted => 'registered',
            self::CheckedIn, self::Waiting, self::Reserved, self::Called,
            self::OnCourt, self::Playing, self::Resting, self::Unavailable => 'checked_in',
            self::Withdrawn => 'cancelled',
            self::CheckedOut => 'completed',
        };
    }

    /**
     * Map from legacy status + queue_state to the new participant state.
     */
    public static function fromLegacy(string $status, ?string $queueState): self
    {
        if ($status === 'cancelled') {
            return self::Withdrawn;
        }

        if ($status === 'no_show' || $status === 'declined') {
            return self::Withdrawn;
        }

        if ($status === 'requested') {
            return self::Requested;
        }

        if ($status === 'completed') {
            return self::CheckedOut;
        }

        if ($status === 'waitlisted') {
            return self::Waitlisted;
        }

        if ($status === 'registered' && $queueState === null) {
            return self::Registered;
        }

        return match ($queueState) {
            'waiting' => self::Waiting,
            'playing' => self::Playing,
            'resting' => self::Resting,
            default => $status === 'checked_in' ? self::CheckedIn : self::Registered,
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
