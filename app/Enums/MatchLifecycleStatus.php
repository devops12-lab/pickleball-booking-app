<?php

namespace App\Enums;

enum MatchLifecycleStatus: string
{
    case Proposed = 'proposed';
    case Generated = 'generated';
    case Reserved = 'reserved';
    case Called = 'called';
    case CourtAssigned = 'court_assigned';
    case Ready = 'ready';
    case InProgress = 'in_progress';
    case Paused = 'paused';
    case AwaitingConfirmation = 'awaiting_confirmation';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case Voided = 'voided';

    public function label(): string
    {
        return match ($this) {
            self::Proposed => 'Proposed',
            self::Generated => 'Generated',
            self::Reserved => 'Reserved',
            self::Called => 'Called',
            self::CourtAssigned => 'Court Assigned',
            self::Ready => 'Ready',
            self::InProgress => 'In Progress',
            self::Paused => 'Paused',
            self::AwaitingConfirmation => 'Awaiting Confirmation',
            self::Completed => 'Completed',
            self::Cancelled => 'Cancelled',
            self::Voided => 'Voided',
        };
    }

    /**
     * @return list<self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Proposed => [self::Generated, self::Reserved, self::Called, self::Cancelled],
            self::Generated => [self::Reserved, self::Cancelled],
            self::Reserved => [self::Called, self::Generated, self::Cancelled],
            self::Called => [self::CourtAssigned, self::Reserved, self::Cancelled],
            self::CourtAssigned => [self::Ready, self::Called, self::Cancelled],
            self::Ready => [self::InProgress, self::Cancelled],
            self::InProgress => [self::Paused, self::AwaitingConfirmation, self::Cancelled, self::Voided],
            self::Paused => [self::InProgress, self::Cancelled, self::Voided],
            self::AwaitingConfirmation => [self::Completed, self::InProgress, self::Voided],
            self::Completed => [self::Voided],
            self::Cancelled => [],
            self::Voided => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedTransitions(), true);
    }

    public function isActive(): bool
    {
        return in_array($this, [self::InProgress, self::Paused], true);
    }

    public function isTerminal(): bool
    {
        return in_array($this, [self::Completed, self::Cancelled, self::Voided], true);
    }

    public function isPreStart(): bool
    {
        return in_array($this, [self::Proposed, self::Generated, self::Reserved, self::Called, self::CourtAssigned, self::Ready], true);
    }

    public function acceptsScoring(): bool
    {
        return in_array($this, [self::InProgress, self::Paused], true);
    }

    /**
     * Map legacy match status values.
     */
    public static function fromLegacy(string $value): self
    {
        return match ($value) {
            'scheduled' => self::Generated,
            'ready' => self::Ready,
            'in_progress' => self::InProgress,
            'completed' => self::Completed,
            default => self::from($value),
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
