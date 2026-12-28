<?php

namespace App\Support;

use App\Models\OpenPlayFeePayment;
use App\Models\OpenPlaySession;
use App\Models\Tournament;
use App\Models\TournamentFeePayment;
use Illuminate\Database\Eloquent\Builder;

/**
 * A GCash or Maya reference number belongs to one transfer, so a host can only
 * accept it once, whichever of their events it was sent for.
 */
class EventFeeReference
{
    public const MESSAGE = 'This reference number was already used for another payment. Check the number on your receipt.';

    /**
     * The player's own unanswered payment for the same event doesn't count:
     * they may be sending the same receipt again.
     */
    public static function isUsed(OpenPlaySession|Tournament $event, string $method, string $reference, int $payerId): bool
    {
        $isTournament = $event instanceof Tournament;
        $host = $isTournament ? FeeRecipient::forTournament($event) : FeeRecipient::forSession($event);

        $sessionFees = self::matching(OpenPlayFeePayment::query(), $host, $method, $reference);
        $tournamentFees = self::matching(TournamentFeePayment::query(), $host, $method, $reference);
        $isOwnRetry = fn (Builder $query) => $query
            ->where($isTournament ? 'tournament_id' : 'open_play_session_id', $event->id)
            ->where('payer_id', $payerId)
            ->where('status', 'pending');

        ($isTournament ? $tournamentFees : $sessionFees)->whereNot($isOwnRetry);

        return $sessionFees->exists() || $tournamentFees->exists();
    }

    /**
     * @param  array{beneficiary_type: string|null, beneficiary_id: int|null}  $host
     */
    private static function matching(Builder $query, array $host, string $method, string $reference): Builder
    {
        return $query
            ->where('beneficiary_type', $host['beneficiary_type'])
            ->where('beneficiary_id', $host['beneficiary_id'])
            ->where('method', $method)
            ->where('reference_number', $reference)
            ->whereIn('status', ['pending', 'confirmed']);
    }
}
