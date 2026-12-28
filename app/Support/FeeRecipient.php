<?php

namespace App\Support;

use App\Models\OpenPlaySession;
use App\Models\Tournament;

/**
 * Who an event's fees belong to. That is always the host, never the staff
 * member or club admin who collected the money. A court fee always belongs to
 * the venue that owns the court.
 */
class FeeRecipient
{
    /**
     * @return array{beneficiary_type: string|null, beneficiary_id: int|null}
     */
    public static function forSession(OpenPlaySession $session, string $kind = 'session_fee'): array
    {
        if ($kind === 'court_fee') {
            return ['beneficiary_type' => 'venue', 'beneficiary_id' => (int) $session->tenant_id];
        }

        if ($session->organizer_type === null || $session->organizer_id === null) {
            return ['beneficiary_type' => null, 'beneficiary_id' => null];
        }

        return ['beneficiary_type' => (string) $session->organizer_type, 'beneficiary_id' => (int) $session->organizer_id];
    }

    /**
     * @return array{beneficiary_type: string, beneficiary_id: int}
     */
    public static function forTournament(Tournament $tournament): array
    {
        return [
            'beneficiary_type' => $tournament->host_type ?: 'venue',
            'beneficiary_id' => (int) ($tournament->host_id ?? $tournament->tenant_id),
        ];
    }
}
