<?php

namespace App\Support;

use App\Models\TenantUser;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Who can umpire: any active account with a role on the platform.
 */
class UmpireDirectory
{
    /**
     * Search by name. An email address must be typed in full, so the search
     * can't be used to collect other people's addresses.
     *
     * @return Collection<int, User>
     */
    public static function search(string $search): Collection
    {
        $search = trim($search);

        return User::query()
            ->with(['tenantUsers.role:id,name', 'playerProfile:user_id'])
            ->where('account_status', 'active')
            ->when($search !== '', function ($query) use ($search): void {
                $query->where(function ($sub) use ($search): void {
                    $sub->where('name', 'like', "%{$search}%")
                        ->orWhere('email', $search);
                });
            })
            ->orderBy('name')
            ->limit(60)
            ->get()
            ->filter(fn (User $user): bool => self::isEligible($user))
            ->take(30)
            ->values();
    }

    public static function find(int $userId): ?User
    {
        $user = User::query()
            ->with(['tenantUsers.role:id,name', 'playerProfile:user_id'])
            ->where('id', $userId)
            ->where('account_status', 'active')
            ->first();

        return $user !== null && self::isEligible($user) ? $user : null;
    }

    public static function isEligible(User $user): bool
    {
        if (! $user->isActive()) {
            return false;
        }

        // Everyone active takes part in some way, except an owner whose venue sign-up
        // isn't finished: that account has no role yet.
        return $user->playerProfile !== null
            || ! $user->isPendingOwnerSignup()
            || $user->organizer_status === 'approved'
            || self::memberships($user)->isNotEmpty();
    }

    /**
     * Read from the loaded list, so naming sixty people doesn't ask the database sixty times.
     *
     * @return Collection<int, TenantUser>
     */
    private static function memberships(User $user): Collection
    {
        return $user->tenantUsers->where('status', 'active');
    }

    public static function roleLabel(User $user): string
    {
        $memberships = self::memberships($user);
        $roles = $user->isActive() ? $memberships->map(fn (TenantUser $membership): ?string => $membership->role?->name) : collect();

        if ($roles->contains('sysadmin') || $roles->contains('admin')) {
            return 'Admin';
        }
        if ($roles->contains('organizer') || ($user->isActive() && $user->organizer_status === 'approved')) {
            return 'Organizer';
        }
        $tenantRoles = $memberships
            ->map(fn ($m) => strtolower((string) ($m->role?->name ?? $m->staff_role ?? '')));
        if ($tenantRoles->contains('club_owner') || $tenantRoles->contains('owner')) {
            return 'Owner';
        }
        if ($tenantRoles->isNotEmpty()) {
            return 'Staff';
        }

        return 'Player';
    }

    /**
     * @return array{id: string, name: string, role_label: string, avatar_url: ?string}
     */
    public static function payload(User $user): array
    {
        return [
            'id' => (string) $user->id,
            'name' => (string) $user->name,
            'role_label' => self::roleLabel($user),
            'avatar_url' => $user->avatar_url ?? null,
        ];
    }
}
