<?php

namespace App\Enums;

enum RotationStrategy: string
{
    case FairQueue = 'fair_queue';
    case Fifo = 'fifo';
    case Random = 'random_fair';
    case WinnersStay = 'winners_stay';
    case WinnersVsWinners = 'winners_vs_winners';
    case KingOfCourt = 'king_of_court';
    case RoundRobin = 'round_robin';
    case SkillBased = 'skill_based';

    public function label(): string
    {
        return match ($this) {
            self::FairQueue => 'Fair Queue Rotation',
            self::Fifo => 'First In, First Out',
            self::Random => 'Random Matchmaking',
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
            self::Fifo => 'Strictly prioritizes players who have waited the longest in the queue.',
            self::Random => 'Randomly generates valid matches while respecting eligibility, game limits, and rest rules.',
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
            'fifo' => self::Fifo,
            'random_fair' => self::Random,
            'random', 'rotating_partners', 'rotating_opponents', 'fair_queue' => self::FairQueue,
            'balanced', 'skill_based' => self::SkillBased,
            'winner_stays', 'winners_stay' => self::WinnersStay,
            'winners_vs_winners' => self::WinnersVsWinners,
            'king_of_the_court', 'king_of_court' => self::KingOfCourt,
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
