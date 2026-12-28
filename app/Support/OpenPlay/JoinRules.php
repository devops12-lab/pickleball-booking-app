<?php

namespace App\Support\OpenPlay;

use App\Models\OpenPlaySession;
use Carbon\CarbonInterface;

/**
 * How people get into a session, as its host set it. A session without these
 * settings works as it always did: join at once, and the waitlist moves up by itself.
 */
final readonly class JoinRules
{
    public const array APPROVALS = ['automatic', 'manual'];

    /** Automatic seats the next player, offer asks them first, manual leaves it to the host. */
    public const array WAITLISTS = ['automatic', 'offer', 'manual'];

    public const int MAX_GUESTS = 4;

    private function __construct(
        public string $approval,
        public string $waitlist,
        public int $offerMinutes,
        public int $guestsPerPlayer,
        public ?int $paymentHours,
        public bool $levelsOnly,
    ) {}

    public static function of(OpenPlaySession $session): self
    {
        $saved = data_get($session->settings, 'join');
        $saved = is_array($saved) ? $saved : [];
        $pick = fn (string $key, array $allowed): string => in_array($saved[$key] ?? null, $allowed, true) ? $saved[$key] : $allowed[0];

        return new self(
            $pick('approval', self::APPROVALS),
            $pick('waitlist', self::WAITLISTS),
            max(5, (int) ($saved['offer_minutes'] ?? 60)),
            min(self::MAX_GUESTS, max(0, (int) ($saved['guests_per_player'] ?? 0))),
            ($saved['payment_hours'] ?? null) === null ? null : max(1, (int) $saved['payment_hours']),
            (bool) ($saved['levels_only'] ?? false),
        );
    }

    /** @return array<string, list<mixed>> */
    public static function validation(): array
    {
        return [
            'join_rules' => ['nullable', 'array'],
            'join_rules.approval' => ['nullable', 'string', 'in:'.implode(',', self::APPROVALS)],
            'join_rules.waitlist' => ['nullable', 'string', 'in:'.implode(',', self::WAITLISTS)],
            'join_rules.offer_minutes' => ['nullable', 'integer', 'min:5', 'max:2880'],
            'join_rules.guests_per_player' => ['nullable', 'integer', 'min:0', 'max:'.self::MAX_GUESTS],
            'join_rules.payment_hours' => ['nullable', 'integer', 'min:1', 'max:336'],
            'join_rules.levels_only' => ['nullable', 'boolean'],
        ];
    }

    /**
     * The session's settings with these rules in them. Its other settings stay.
     *
     * @param  array<string, mixed>|null  $settings
     * @param  array<string, mixed>|null  $input
     * @return array<string, mixed>|null
     */
    public static function merge(?array $settings, ?array $input): ?array
    {
        if ($input === null) {
            return $settings;
        }

        $known = array_intersect_key($input, array_flip(['approval', 'waitlist', 'offer_minutes', 'guests_per_player', 'payment_hours', 'levels_only']));

        return [...($settings ?? []), 'join' => [...($settings['join'] ?? []), ...$known]];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'approval' => $this->approval,
            'waitlist' => $this->waitlist,
            'offer_minutes' => $this->offerMinutes,
            'guests_per_player' => $this->guestsPerPlayer,
            'payment_hours' => $this->paymentHours,
            'levels_only' => $this->levelsOnly,
        ];
    }

    public function needsApproval(): bool
    {
        return $this->approval === 'manual';
    }

    /** When a fee has to be in. Never later than the start, and null when the host set no limit. */
    public function paymentDue(OpenPlaySession $session, float $fee): ?CarbonInterface
    {
        if ($this->paymentHours === null || $fee <= 0) {
            return null;
        }

        $due = now()->addHours($this->paymentHours);

        return $session->starts_at !== null && $due->greaterThan($session->starts_at) ? $session->starts_at->copy() : $due;
    }
}
