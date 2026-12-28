<?php

namespace App\Support\Compat;

use App\Models\ClubMember;
use App\Models\PlayerProfile;
use App\Models\TenantUser;
use App\Models\User;

/**
 * The `Me` object from packages/api/src/types.ts, built from this backend's
 * tables.
 *
 * The SPA's "club" is a venue tenant, so memberships come from tenant_users
 * (not club_members, which are community groups) and the permission list is the
 * one the SPA uses to decide which buttons to show. Real enforcement stays on
 * the role-scoped routes server-side.
 */
class MePayload
{
    /**
     * @var list<string>
     */
    public const OWNER_PERMISSIONS = [
        'viewClub',
        'updateClub',
        'manageCourts',
        'manageCourtSchedules',
        'viewBookings',
        'createWalkInBooking',
        'recordOnsitePayment',
        'adjustOnsitePayment',
        'cancelBooking',
        'manageOpenPlay',
        'approvePlayerOpenPlay',
        'checkInOpenPlay',
        'manageClubMembers',
        'manageClubStaff',
        'viewClubReports',
        'manageClubSubscription',
    ];

    /**
     * Venue manager: runs daily operations, courts, schedules, open play,
     * tournaments, and financial reports — but not venue settings, staff, or billing.
     *
     * @var list<string>
     */
    public const MANAGER_PERMISSIONS = [
        'viewClub',
        'manageCourts',
        'manageCourtSchedules',
        'viewBookings',
        'createWalkInBooking',
        'recordOnsitePayment',
        'adjustOnsitePayment',
        'cancelBooking',
        'manageOpenPlay',
        'approvePlayerOpenPlay',
        'checkInOpenPlay',
        'viewClubReports',
    ];

    /**
     * Front desk staff: bookings, walk-ins, onsite payments, receipt reviews,
     * cancellations, and open-play check-in / player approvals.
     *
     * @var list<string>
     */
    public const FRONTDESK_PERMISSIONS = [
        'viewClub',
        'viewBookings',
        'createWalkInBooking',
        'recordOnsitePayment',
        'cancelBooking',
        'approvePlayerOpenPlay',
        'checkInOpenPlay',
    ];

    /**
     * Court scorer: live match scoring, viewing bookings/matches, and check-in.
     *
     * @var list<string>
     */
    public const SCORER_PERMISSIONS = [
        'viewClub',
        'viewBookings',
        'checkInOpenPlay',
    ];

    /**
     * Backward-compatible alias for default frontdesk staff permissions.
     *
     * @var list<string>
     */
    public const STAFF_PERMISSIONS = self::FRONTDESK_PERMISSIONS;

    /** Owner or admin of an active community club. */
    private static function runsAClub(User $user): bool
    {
        return ClubMember::query()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->whereIn('role', ['owner', 'admin', 'manager', 'organizer'])
            ->exists();
    }

    /**
     * @return array<string, mixed>
     */
    public static function for(User $user): array
    {
        $rows = TenantUser::query()
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->with(['tenant', 'role'])
            ->get()
            ->filter(fn (TenantUser $row) => $row->tenant !== null && $row->role !== null);

        $isAdmin = $rows->contains(
            fn (TenantUser $row): bool => $row->tenant->slug === 'platform-admin' && $row->role->name === 'admin'
        );
        $isSysadmin = $rows->contains(
            fn (TenantUser $row): bool => $row->tenant->slug === 'platform-admin' && $row->role->name === 'sysadmin'
        );

        $globalRoles = [];
        if ($isAdmin) {
            $globalRoles[] = 'admin';
        }
        if ($isSysadmin) {
            $globalRoles[] = 'sysadmin';
        }

        $memberships = $rows
            ->filter(fn (TenantUser $row) => $row->tenant->slug !== 'platform-admin')
            ->map(function (TenantUser $row): ?array {
                $roleKey = match ($row->role->name) {
                    'owner' => 'owner',
                    'staff' => 'staff',
                    default => null,
                };

                if ($roleKey === null) {
                    return null;
                }

                // Only the staff roles the apps know; anything else gets front-desk access.
                $staffRole = $roleKey === 'staff'
                    ? (in_array($row->staff_role, ['manager', 'frontdesk', 'scorer'], true) ? $row->staff_role : 'frontdesk')
                    : null;

                $permissions = match ($roleKey) {
                    'owner' => self::OWNER_PERMISSIONS,
                    'staff' => match ($staffRole) {
                        'manager' => self::MANAGER_PERMISSIONS,
                        'scorer' => self::SCORER_PERMISSIONS,
                        default => self::FRONTDESK_PERMISSIONS,
                    },
                };

                return [
                    'club_id' => (string) $row->tenant_id,
                    'club_slug' => $row->tenant->slug,
                    'club_name' => $row->tenant->name,
                    'role_key' => $roleKey,
                    'staff_role' => $staffRole,
                    'permissions' => $permissions,
                ];
            })
            ->filter()
            ->values()
            ->all();

        $profile = PlayerProfile::query()->where('user_id', $user->id)->first();
        $hasProfile = $profile !== null;
        $isOrganizer = $user->isOrganizer();

        return [
            'id' => (string) $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            // Normalized: a stored "Male" or "other" must never make the account unreadable to the apps.
            'gender' => ($isAdmin || $isSysadmin) ? null : Contract::normalizeGender($user->gender),
            'avatar_url' => Contract::avatarUrl($user->avatar),
            'auth_provider' => $user->auth_provider === User::AUTH_PROVIDER_GOOGLE ? User::AUTH_PROVIDER_GOOGLE : User::AUTH_PROVIDER_PASSWORD,
            'two_step_enabled' => (bool) $user->mfa_enabled,
            'global_roles' => $globalRoles,
            'is_organizer' => $isOrganizer,
            'pending_owner' => $user->isPendingOwnerSignup(),
            'can_start_club' => $user->canStartClub(),
            'can_organize' => $isOrganizer || self::runsAClub($user),
            'has_player_profile' => $hasProfile,
            // Player-only accounts must make the one-time male/female choice
            // before the player app lets them do anything else. Platform admins
            // are exempt and never get a gender.
            'needs_gender' => ! $isAdmin
                && ! $isSysadmin
                && $user->isPlayerOnly()
                && Contract::normalizeGender($user->gender) === null,
            'email_verified' => $user->email_verified_at !== null,
            // Onboarding is for player accounts only: owners, staff, organizers and
            // admins never get it. Registration creates the profile row up front, so
            // a row alone isn't enough: onboarding ends once a home barangay is saved.
            // A Google owner signup still waiting for its venue is not a player either.
            'needs_onboarding' => $user->isPlayerOnly()
                && ($profile === null || $profile->onboarded_at === null)
                && $memberships === [],
            'memberships' => $memberships,
        ];
    }
}
