<?php

namespace App\Services\OpenPlay;

use App\Models\OpenPlaySession;
use App\Models\User;
use App\Services\OrganizerCourtBookings;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who can host open play, whose sessions wait for the venue, and who answers.
 *
 * - The venue's owner uses the venue's own courts, so nothing waits.
 * - Staff wait for the owner, whatever their staff role.
 * - Organizers and players wait for the owner or a manager. A manager never
 *   answers for their own session, or for another staff member's.
 */
class HostingRules
{
    /** Requests a player can have waiting, so one account can't flood a venue. */
    public const int MAX_WAITING = 3;

    /** owner, manager, frontdesk or scorer; null for someone who doesn't work there. */
    public function roleAt(int $userId, ?int $venueId): ?string
    {
        if ($venueId === null) {
            return null;
        }

        $roles = $this->team($venueId)->where('user_id', $userId)->pluck('role');

        return collect(['owner', 'manager', 'frontdesk', 'scorer'])->first(fn (string $role): bool => $roles->contains($role));
    }

    /** Whether courts chosen by this person have to be agreed to by someone else. */
    public function needsApproval(int $userId, int $venueId): bool
    {
        return $this->roleAt($userId, $venueId) !== 'owner';
    }

    /** Why someone can't host under their own name, or null when they can. */
    public function personalRefusal(User $user): ?string
    {
        if ($user->isOrganizer()) {
            return null;
        }

        if (! $user->isPlayerOnly()) {
            return 'Only player and organizer accounts can host sessions under their own name.';
        }

        return $user->email_verified_at === null ? 'Verify your email address before you host a session.' : null;
    }

    /** A host without an organizer account: CourtFlex venues, casual games, and cash only. */
    public function isPlayerHost(?string $hostType, ?User $host): bool
    {
        return $hostType === 'personal' && $host !== null && ! $host->isOrganizer();
    }

    /** Whether the player already has as many requests waiting as allowed. */
    public function hasTooManyWaiting(User $host, ?int $exceptSessionId = null): bool
    {
        // Two requests sent at the same moment are counted one after the other.
        User::query()->whereKey($host->id)->lockForUpdate()->first();

        return OpenPlaySession::query()
            ->where('host_id', $host->id)
            ->where('organizer_type', 'personal')
            ->where('status', 'pending_approval')
            ->where('starts_at', '>', now())
            ->when($exceptSessionId !== null, fn ($query) => $query->whereKeyNot($exceptSessionId))
            ->count() >= self::MAX_WAITING;
    }

    /**
     * The people who can answer this session's request.
     *
     * @return Collection<int, object{user_id: int, account: string, role: string}>
     */
    public function approvers(OpenPlaySession $session): Collection
    {
        if ($session->tenant_id === null) {
            return collect();
        }

        $team = $this->team((int) $session->tenant_id);
        $hostId = (int) $session->host_id;
        $isFromStaff = ! OrganizerCourtBookings::isOutsideHost($session->organizer_type)
            || $team->contains(fn (object $member): bool => $member->user_id === $hostId && $member->role !== 'owner');

        return $team
            ->filter(fn (object $member): bool => $member->role === 'owner'
                || (! $isFromStaff && $member->role === 'manager' && $member->user_id !== $hostId))
            ->unique('user_id')
            ->values();
    }

    public function canApprove(OpenPlaySession $session, ?int $userId): bool
    {
        return $userId !== null && $this->approvers($session)->contains('user_id', $userId);
    }

    /**
     * @return Collection<int, object{user_id: int, account: string, role: string}>
     */
    private function team(int $venueId): Collection
    {
        return DB::table('tenant_users')
            ->join('roles', 'roles.id', '=', 'tenant_users.role_id')
            ->where('tenant_users.tenant_id', $venueId)
            ->where('tenant_users.status', 'active')
            ->whereIn('roles.name', ['owner', 'staff'])
            ->orderBy('roles.name')
            ->get(['tenant_users.user_id', 'roles.name', 'tenant_users.staff_role'])
            ->map(fn (object $row): object => (object) [
                'user_id' => (int) $row->user_id,
                'account' => (string) $row->name,
                // Staff without a known role get front-desk access everywhere else too.
                'role' => $row->name === 'owner'
                    ? 'owner'
                    : (in_array($row->staff_role, ['manager', 'scorer'], true) ? $row->staff_role : 'frontdesk'),
            ]);
    }
}
