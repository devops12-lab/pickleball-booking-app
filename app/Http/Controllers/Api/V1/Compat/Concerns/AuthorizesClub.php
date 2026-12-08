<?php

namespace App\Http\Controllers\Api\V1\Compat\Concerns;

use App\Models\Tenant;
use App\Models\TenantUser;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * A compat "club" is a venue tenant. Only its own active owner or staff may
 * access shared venue desk routes (`denyUnlessMember`), and only its active
 * owner may perform owner-only venue management (`denyUnlessOwner`).
 */
trait AuthorizesClub
{
    protected function denyUnlessMember(Tenant $club): ?JsonResponse
    {
        return $this->denyUnlessVenueRoles($club, ['owner', 'staff'], 'You do not have access to this venue.');
    }

    protected function denyUnlessOwner(Tenant $club): ?JsonResponse
    {
        return $this->denyUnlessVenueRoles($club, ['owner'], 'Only the venue owner can perform this action.');
    }

    /**
     * Allow the venue owner or a staff member with staff_role = 'manager'.
     */
    protected function denyUnlessOwnerOrManager(Tenant $club): ?JsonResponse
    {
        return $this->denyUnlessVenueAccess(
            $club,
            allowedRoles: ['owner', 'staff'],
            allowedStaffRoles: ['manager'],
            forbiddenMessage: 'Only the venue owner or manager can perform this action.'
        );
    }

    /**
     * Allow the venue owner, manager, or frontdesk staff (blocks scorer from desk mutations).
     */
    protected function denyUnlessFrontdeskOrAbove(Tenant $club): ?JsonResponse
    {
        return $this->denyUnlessVenueAccess(
            $club,
            allowedRoles: ['owner', 'staff'],
            allowedStaffRoles: ['manager', 'frontdesk'],
            forbiddenMessage: 'Only the venue owner, manager, or front desk staff can perform this action.'
        );
    }

    /**
     * @param  list<string>  $allowedRoles
     */
    protected function denyUnlessVenueRoles(Tenant $club, array $allowedRoles, string $forbiddenMessage): ?JsonResponse
    {
        return $this->denyUnlessVenueAccess($club, $allowedRoles, null, $forbiddenMessage);
    }

    /**
     * @param  list<string>  $allowedRoles
     * @param  list<string>|null  $allowedStaffRoles
     */
    protected function denyUnlessVenueAccess(
        Tenant $club,
        array $allowedRoles,
        ?array $allowedStaffRoles,
        string $forbiddenMessage,
    ): ?JsonResponse {
        $user = request()->user();

        if (! $user) {
            return $this->errorResponse('Unauthenticated.', code: Response::HTTP_UNAUTHORIZED);
        }

        // A suspension or decline stops changes, but the owner can still read
        // the club page to see the status and the reason.
        if (! request()->isMethod('GET') && ! request()->isMethod('HEAD')) {
            $club->loadMissing('venueProfile');
            $status = $club->venueProfile?->status;

            if ($status === 'suspended' || $status === 'rejected') {
                $message = $status === 'suspended'
                    ? "This venue is suspended by CourtFlex, so it can't be changed."
                    : "CourtFlex declined this venue, so it can't be changed.";

                return $this->errorResponse(
                    $message.' Contact support.',
                    code: Response::HTTP_FORBIDDEN
                );
            }
        }

        $query = TenantUser::query()
            ->where('tenant_id', $club->id)
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->whereHas('role', fn ($q) => $q->whereIn('name', $allowedRoles));

        if ($allowedStaffRoles !== null) {
            $query->where(function ($q) use ($allowedStaffRoles): void {
                $q->whereHas('role', fn ($r) => $r->where('name', 'owner'))
                    ->orWhere(function ($staffQuery) use ($allowedStaffRoles): void {
                        $staffQuery->whereHas('role', fn ($r) => $r->where('name', 'staff'))
                            ->where(function ($sub) use ($allowedStaffRoles): void {
                                $sub->whereIn('staff_role', $allowedStaffRoles);
                                if (in_array('frontdesk', $allowedStaffRoles, true)) {
                                    $sub->orWhereNull('staff_role');
                                }
                            });
                    });
            });
        }

        if (! $query->exists()) {
            return $this->errorResponse(
                $forbiddenMessage,
                code: Response::HTTP_FORBIDDEN
            );
        }

        return null;
    }

    protected function belongsToClub(Tenant $club, ?int $tenantId): bool
    {
        return $tenantId !== null && (int) $tenantId === (int) $club->id;
    }
}
