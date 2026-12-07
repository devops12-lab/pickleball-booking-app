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
     * Front desk and court staff: run the day, but not the venue's money or people.
     *
     * @var list<string>
     */
    public const STAFF_PERMISSIONS = [
        'viewClub',
        'viewBookings',
        'createWalkInBooking',
        'recordOnsitePayment',
        'cancelBooking',
        'manageOpenPlay',
        'approvePlayerOpenPlay',
        'checkInOpenPlay',
    ];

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
                    'organizer' => 'organizer',
                    'staff' => 'staff',
                    default => null,
                };

                if ($roleKey === null) {
                    return null;
                }

                return [
                    'club_id' => (string) $row->tenant_id,
                    'club_slug' => $row->tenant->slug,
                    'club_name' => $row->tenant->name,
                    'role_key' => $roleKey,
                    'staff_role' => $roleKey === 'staff' ? ($row->staff_role ?: 'frontdesk') : null,
                    'permissions' => $roleKey === 'staff'
                        ? self::STAFF_PERMISSIONS
                        : self::OWNER_PERMISSIONS,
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
            'avatar_url' => $user->avatar,
            'global_roles' => $globalRoles,
            'is_organizer' => $isOrganizer,
            'can_start_club' => $user->canStartClub(),
            'can_organize' => $isOrganizer || self::runsAClub($user),
            'has_player_profile' => $hasProfile,
            'email_verified' => $user->email_verified_at !== null,
            // Onboarding is for player accounts only: owners, staff, organizers and
            // admins never get it. Registration creates the profile row up front, so
            // a row alone isn't enough: onboarding ends once a home barangay is saved.
            'needs_onboarding' => $user->isPlayerOnly()
                && ($profile === null || $profile->onboarded_at === null)
                && $memberships === [],
            'memberships' => $memberships,
        ];
    }
}
