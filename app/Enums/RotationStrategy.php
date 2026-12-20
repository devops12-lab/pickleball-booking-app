<?php

namespace App\Enums;

enum RotationStrategy: string
{
    case FairQueue = 'fair_queue';
    case WinnersStay = 'winners_stay';
    case WinnersVsWinners = 'winners_vs_winners';
    case KingOfCourt = 'king_of_court';
    case RoundRobin = 'round_robin';
    case SkillBased = 'skill_based';

    public function label(): string
    {
        return match ($this) {
            self::FairQueue => 'Fair Queue Rotation',
            self::WinnersStay => 'Winners Stay',
            self::WinnersVsWinners => 'Winners vs. Winners',
            self::KingOfCourt => 'King of the Court',
            self::RoundRobin => 'Round Robin',
            self::SkillBased => 'Skill-Based Rotation',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::FairQueue => 'All players return to the queue after each match. Matchups prioritize fairness based on waiting time, games played, and partner diversity.',
            self::WinnersStay => 'Winning team stays on the court and faces new challengers from the queue. Configurable consecutive-win limits prevent court monopolization.',
            self::WinnersVsWinners => 'Winners from different courts face each other in the next round. Losers also continue playing against other losers. No permanent elimination.',
            self::KingOfCourt => 'Multiple ranked courts. Winners advance to higher-ranked courts, losers move down. The king court is the top position.',
            self::RoundRobin => 'Pre-generated schedule where every player or team faces every other. Supports fixed teams and rotating partners.',
            self::SkillBased => 'Players are grouped by skill rating into balanced matchups. Uses configurable skill bands and rating-based pairing.',
        };
    }

    /**
     * Whether this strategy requires tracking which team won to determine next matchups.
     */
    public function requiresWinnerTracking(): bool
    {
        return in_array($this, [self::WinnersStay, self::WinnersVsWinners, self::KingOfCourt], true);
    }

    /**
     * Whether this strategy supports competitive bracket visualization.
     */
    public function supportsBrackets(): bool
    {
        return in_array($this, [self::WinnersVsWinners, self::KingOfCourt, self::RoundRobin], true);
    }

    /**
     * Map from legacy match_format values.
     */
    public static function fromLegacy(string $format): self
    {
        return match ($format) {
            'random', 'rotating_partners', 'rotating_opponents' => self::FairQueue,
            'winner_stays' => self::WinnersStay,
            'king_of_the_court' => self::KingOfCourt,
            'round_robin' => self::RoundRobin,
            default => self::FairQueue,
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
