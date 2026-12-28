<?php

namespace App\Enums;

enum CourtAllocationStatus: string
{
    case Available = 'available';
    case Reserved = 'reserved';
    case Assigned = 'assigned';
    case InPlay = 'in_play';
    case Transitioning = 'transitioning';
    case Paused = 'paused';
    case Maintenance = 'maintenance'; // Temporarily unavailable.
    case Closed = 'closed';

    /** The host stopped new matches here. */
    private const array HELD = [self::Paused, self::Maintenance, self::Closed];

    public function label(): string
    {
        return match ($this) {
            self::Available => 'Available',
            self::Reserved => 'Reserved',
            self::Assigned => 'Assigned',
            self::InPlay => 'In Play',
            self::Transitioning => 'Transitioning',
            self::Paused => 'Paused',
            self::Maintenance => 'Unavailable',
            self::Closed => 'Closed',
        };
    }

    /**
     * @return list<self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Available => [self::Reserved, ...self::HELD],
            self::Reserved => [self::Assigned, self::Available],
            self::Assigned => [self::InPlay, self::Available],
            self::InPlay => [self::Transitioning],
            self::Transitioning => [self::Available, ...self::HELD],
            self::Paused, self::Maintenance, self::Closed => [self::Available, ...self::HELD],
        };
    }

    public function canTransitionTo(self $target): bool
    {
        return in_array($target, $this->allowedTransitions(), true);
    }

    public function isAvailableForMatch(): bool
    {
        return $this === self::Available;
    }

    public function isOccupied(): bool
    {
        return in_array($this, [self::Reserved, self::Assigned, self::InPlay], true);
    }

    public function isHeld(): bool
    {
        return in_array($this, self::HELD, true);
    }

    /** @return list<string> */
    public static function heldValues(): array
    {
        return array_column(self::HELD, 'value');
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
