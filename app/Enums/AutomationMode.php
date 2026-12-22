<?php

namespace App\Enums;

enum AutomationMode: string
{
    case Manual = 'manual';
    case SemiAuto = 'semi_auto';
    case FullAuto = 'full_auto';

    public function label(): string
    {
        return match ($this) {
            self::Manual => 'Manual',
            self::SemiAuto => 'Semi-Automatic',
            self::FullAuto => 'Fully Automatic',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Manual => 'Organizers manually pick players, teams, and courts for every match.',
            self::SemiAuto => 'Engine recommends balanced matchups and courts; organizer confirms before calling players.',
            self::FullAuto => 'Automatically selects players, balances teams, assigns free courts, and advances playoffs.',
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
