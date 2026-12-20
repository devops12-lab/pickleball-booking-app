<?php

namespace App\Enums;

enum CourtAllocationStatus: string
{
    case Available = 'available';
    case Reserved = 'reserved';
    case Assigned = 'assigned';
    case InPlay = 'in_play';
    case Transitioning = 'transitioning';
    case Maintenance = 'maintenance';

    public function label(): string
    {
        return match ($this) {
            self::Available => 'Available',
            self::Reserved => 'Reserved',
            self::Assigned => 'Assigned',
            self::InPlay => 'In Play',
            self::Transitioning => 'Transitioning',
            self::Maintenance => 'Maintenance',
        };
    }

    /**
     * @return list<self>
     */
    public function allowedTransitions(): array
    {
        return match ($this) {
            self::Available => [self::Reserved, self::Maintenance],
            self::Reserved => [self::Assigned, self::Available],
            self::Assigned => [self::InPlay, self::Available],
            self::InPlay => [self::Transitioning],
            self::Transitioning => [self::Available, self::Maintenance],
            self::Maintenance => [self::Available],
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

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
