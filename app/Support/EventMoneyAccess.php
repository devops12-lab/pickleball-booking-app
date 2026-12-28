<?php

namespace App\Support;

use App\Models\OpenPlaySession;
use App\Models\TenantUser;
use App\Models\Tournament;
use App\Support\Compat\CompetitionView;
use App\Support\Compat\Contract;

/**
 * Who may handle the money of a session or a tournament. Running an event and
 * handling its money are separate at a venue: a scorer can do the first only.
 */
class EventMoneyAccess
{
    /** Record a payment, confirm a receipt and see payment details. */
    public static function canRecord(OpenPlaySession|Tournament $event, ?int $userId): bool
    {
        return self::allows($event, $userId, ['manager', 'frontdesk']);
    }

    /** Give money back. At a venue that takes the owner or a manager. */
    public static function canRefund(OpenPlaySession|Tournament $event, ?int $userId): bool
    {
        return self::allows($event, $userId, ['manager']);
    }

    /**
     * An active owner, or active staff with one of these staff roles. Staff
     * without a role work the front desk.
     *
     * @param  list<string>  $staffRoles
     */
    public static function hasVenueRole(int $tenantId, int $userId, array $staffRoles): bool
    {
        return TenantUser::query()
            ->where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->where(fn ($query) => $query
                ->whereHas('role', fn ($role) => $role->where('name', 'owner'))
                ->orWhere(fn ($staff) => $staff
                    ->whereHas('role', fn ($role) => $role->where('name', 'staff'))
                    ->where(fn ($sub) => $sub
                        ->whereIn('staff_role', $staffRoles)
                        ->when(in_array('frontdesk', $staffRoles, true), fn ($q) => $q->orWhereNull('staff_role')))))
            ->exists();
    }

    /**
     * @param  list<string>  $staffRoles
     */
    private static function allows(OpenPlaySession|Tournament $event, ?int $userId, array $staffRoles): bool
    {
        if ($userId === null) {
            return false;
        }

        $host = $event instanceof Tournament
            ? FeeRecipient::forTournament($event)
            : FeeRecipient::forSession($event);

        if (($host['beneficiary_type'] ?? 'venue') === 'venue') {
            return self::hasVenueRole((int) ($host['beneficiary_id'] ?? $event->tenant_id), $userId, $staffRoles);
        }

        return $event instanceof Tournament
            ? CompetitionView::canManage($event, $userId)
            : Contract::ownsOpenPlay($event, $userId);
    }
}
