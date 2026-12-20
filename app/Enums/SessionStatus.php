<?php

namespace App\Enums;

enum SessionStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case RegistrationOpen = 'registration_open';
    case CheckInOpen = 'check_in_open';
    case Ready = 'ready';
    case InProgress = 'in_progress';
    case Paused = 'paused';
    case Completing = 'completing';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Published => 'Published',
            self::RegistrationOpen => 'Registration Open',
            self::CheckInOpen => 'Check-In Open',
            self::Ready => 'Ready',
            self::InProgress => 'In Progress',
            self::Paused => 'Paused',
            self::Completing => 'Completing',
            self::Completed => 'Completed',
            self::Cancelled => 'Cancelled',
        };
    }

    /**
     * @return list<self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Draft => [self::Published, self::Cancelled],
            // A published session is already open for registration, so the next
            // step can be check-in without a separate registration stage.
            self::Published => [self::RegistrationOpen, self::CheckInOpen, self::Cancelled],
            self::RegistrationOpen => [self::CheckInOpen, self::Cancelled],
            self::CheckInOpen => [self::Ready, self::Cancelled],
            self::Ready => [self::InProgress, self::Cancelled],
            self::InProgress => [self::Paused, self::Completing, self::Cancelled],
            self::Paused => [self::InProgress, self::Completing, self::Cancelled],
            self::Completing => [self::Completed],
            self::Completed => [],
            self::Cancelled => [],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedTransitions(), true);
    }

    public function isActive(): bool
    {
        return in_array($this, [self::InProgress, self::Paused, self::Completing], true);
    }

    public function isTerminal(): bool
    {
        return in_array($this, [self::Completed, self::Cancelled], true);
    }

    public function acceptsRegistrations(): bool
    {
        return in_array($this, [self::Published, self::RegistrationOpen, self::CheckInOpen], true);
    }

    public function acceptsCheckIn(): bool
    {
        return in_array($this, [
            self::CheckInOpen,
            self::Ready,
            self::InProgress,
        ], true);
    }

    public function acceptsMatchmaking(): bool
    {
        return $this === self::InProgress;
    }

    /**
     * Map legacy status values to this enum.
     */
    public static function fromLegacy(string $value): self
    {
        return match ($value) {
            'scheduled', 'pending_approval' => self::Draft,
            'published' => self::Published,
            'registration_open' => self::RegistrationOpen,
            'check_in_open' => self::CheckInOpen,
            'ready' => self::Ready,
            'live', 'in_progress' => self::InProgress,
            'paused' => self::Paused,
            'completing' => self::Completing,
            'completed' => self::Completed,
            'cancelled' => self::Cancelled,
            'rejected' => self::Cancelled,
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
