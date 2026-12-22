<?php

namespace App\Enums;

enum CompetitionStage: string
{
    case Qualifying = 'qualifying';
    case QualifyingPaused = 'qualifying_paused';
    case PlayoffPending = 'playoff_pending';
    case Playoffs = 'playoffs';
    case Completed = 'completed';

    public function label(): string
    {
        return match ($this) {
            self::Qualifying => 'Qualifying',
            self::QualifyingPaused => 'Qualifying Paused',
            self::PlayoffPending => 'Playoffs Pending',
            self::Playoffs => 'Playoffs',
            self::Completed => 'Completed',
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
