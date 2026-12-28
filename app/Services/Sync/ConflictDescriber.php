<?php

namespace App\Services\Sync;

use App\Models\SyncConflict;
use App\Models\SyncOperation;

/**
 * Plain words for a conflict on the review screen: what the change was and why it
 * wasn't applied. Built from the change itself, never from anything secret.
 */
class ConflictDescriber
{
    /** @var array<string, string> */
    private const REASONS = [
        'slot_taken' => 'The court time was booked by someone else while this device was offline.',
        'desk_refused' => "The desk couldn't record it on CourtFlex.",
        'held_by_other_device' => 'Another device was running this event offline at the time.',
        'bracket_changed' => 'An earlier result in the draw came out differently on CourtFlex.',
        'state_changed' => 'It had changed on CourtFlex in the meantime.',
        'version_mismatch' => 'It had been changed on another device.',
        'record_deleted' => 'It was removed on CourtFlex.',
        'score_divergence' => 'This match was scored on another device too, so the scores differ.',
        'court_unavailable' => "The court isn't available anymore.",
        'payment_verification_required' => 'Payments other than cash need to be checked online.',
    ];

    public static function reason(?string $reason): string
    {
        return self::REASONS[(string) $reason] ?? 'It clashed with what CourtFlex already had.';
    }

    public static function summary(SyncConflict $conflict): string
    {
        return self::describe((string) $conflict->entity_type, $conflict->local_payload ?? []);
    }

    public static function operation(SyncOperation $operation): string
    {
        return self::describe((string) $operation->entity_type, $operation->payload ?? []);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function describe(string $type, array $payload): string
    {
        $body = is_array($payload['body'] ?? null) ? $payload['body'] : [];

        return match ($type) {
            'desk' => ($payload['kind'] ?? null) === 'cash_payment'
                ? 'Cash payment of ₱'.number_format((float) ($body['amount'] ?? 0), 2)
                : 'Walk-in booking'.(isset($body['guest_name']) ? ' for '.mb_substr((string) $body['guest_name'], 0, 60) : ''),
            'open_play_console' => match ($payload['kind'] ?? null) {
                'participant' => 'Open play: '.str_replace('-', ' ', (string) ($payload['control'] ?? 'player change')),
                'create_match' => 'Open play: a new match',
                'match' => 'Open play: '.(string) ($payload['action'] ?? 'match').' a match',
                'court_scorer' => 'Open play: a court umpire',
                default => 'Open play change',
            },
            'open_play_participant' => 'Open play: player change',
            'tournament_console' => 'Tournament: the next knockout match',
            'match_score_event' => ($payload['type'] ?? null) === 'undo' ? 'An undone point' : 'A point scored',
            'match_result' => 'A match result'.(isset($payload['score']) ? ' ('.mb_substr((string) $payload['score'], 0, 30).')' : ''),
            'booking' => 'A booking',
            default => 'A change',
        };
    }
}
