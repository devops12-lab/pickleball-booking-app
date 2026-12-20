<?php

namespace App\Policies;

use App\Models\OpenPlaySession;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class OpenPlaySessionPolicy
{
    /**
     * Anyone can view published or active sessions.
     * Draft/pending sessions require management access or participation.
     */
    public function view(User $user, OpenPlaySession $session): bool
    {
        if ($session->status->acceptsRegistrations() || $session->status->isActive()) {
            return true;
        }

        return $this->manage($user, $session);
    }

    /**
     * User can create sessions if they are an organizer, venue owner, or staff.
     */
    public function create(User $user): bool
    {
        return $user->isActive();
    }

    /**
     * User can manage (update, control lifecycle, manage participants) if they are
     * the host, a club admin/organizer, or venue staff.
     */
    public function manage(User $user, OpenPlaySession $session): bool
    {
        return $this->isSessionManager($session, $user->id);
    }

    /**
     * User can edit the session's details.
     */
    public function update(User $user, OpenPlaySession $session): bool
    {
        return $this->isSessionManager($session, $user->id);
    }

    /**
     * User can publish the session (draft → published) and move it through
     * registration/check-in stages.
     */
    public function publish(User $user, OpenPlaySession $session): bool
    {
        return $this->isSessionManager($session, $user->id);
    }

    /**
     * User can cancel the session.
     */
    public function cancel(User $user, OpenPlaySession $session): bool
    {
        return $this->isSessionManager($session, $user->id);
    }

    /**
     * User can join/leave as a player.
     */
    public function participate(User $user, OpenPlaySession $session): bool
    {
        return $user->isActive();
    }

    /**
     * User can score matches in the session if they are a session manager.
     */
    public function score(User $user, OpenPlaySession $session): bool
    {
        return $this->isSessionManager($session, $user->id);
    }

    /**
     * User can delete the session if they are the host and no money has been recorded.
     */
    public function delete(User $user, OpenPlaySession $session): bool
    {
        if (! $this->isSessionManager($session, $user->id)) {
            return false;
        }

        return ! $session->feePayments()->exists();
    }

    /**
     * User can approve/reject the session if they are venue staff.
     */
    public function approve(User $user, OpenPlaySession $session): bool
    {
        return DB::table('tenant_users')
            ->where('tenant_id', $session->tenant_id)
            ->where('user_id', $user->id)
            ->where('status', 'active')
            ->exists();
    }

    /**
     * Core authorization check: is the user a session manager?
     *
     * Mirrors the existing Contract::canManageOpenPlay() logic.
     */
    private function isSessionManager(OpenPlaySession $session, int $userId): bool
    {
        // Host can always manage
        if ((int) $session->host_id === $userId) {
            return true;
        }

        // Community organizer (club members with management roles)
        if ($session->organizer_type === 'community') {
            return DB::table('club_members')
                ->where('club_id', $session->organizer_id)
                ->where('user_id', $userId)
                ->whereIn('role', ['owner', 'admin', 'manager', 'organizer'])
                ->where('status', 'active')
                ->exists();
        }

        // Personal organizers cannot delegate
        if ($session->organizer_type === 'personal') {
            return false;
        }

        // Venue staff (owner/staff)
        return DB::table('tenant_users')
            ->join('roles', 'roles.id', '=', 'tenant_users.role_id')
            ->where('tenant_users.tenant_id', $session->tenant_id)
            ->where('tenant_users.user_id', $userId)
            ->where('tenant_users.status', 'active')
            ->whereIn('roles.name', ['owner', 'staff'])
            ->exists();
    }
}
