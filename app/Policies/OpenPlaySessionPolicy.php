<?php

namespace App\Policies;

use App\Enums\SessionStatus;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlaySession;
use App\Models\User;
use App\Support\Compat\Contract;
use App\Support\EventVisibility;
use Illuminate\Support\Facades\DB;

class OpenPlaySessionPolicy
{
    /**
     * Anyone can view published or active sessions.
     * Draft/pending sessions require management access or participation.
     */
    public function view(User $user, OpenPlaySession $session): bool
    {
        if (($session->status->acceptsRegistrations() || $session->status->isActive())
            && EventVisibility::canOpen($session, (int) $user->id)) {
            return true;
        }

        // Whoever played keeps the standings and the bracket after the session ends.
        if ($session->status === SessionStatus::Completed && $this->tookPart($user, $session)) {
            return true;
        }

        return $this->manage($user, $session);
    }

    /**
     * Full names, results and the line are for the people in the session. Everyone
     * else follows the live page, where players who limited their profile are masked.
     */
    public function viewPlayers(User $user, OpenPlaySession $session): bool
    {
        return $this->view($user, $session) && EventVisibility::isKnownToSession($session, (int) $user->id);
    }

    private function tookPart(User $user, OpenPlaySession $session): bool
    {
        return OpenPlayParticipant::query()
            ->where('open_play_session_id', $session->id)
            ->where('user_id', $user->id)
            ->whereNotIn('status', [...OpenPlayParticipant::NOT_IN, 'waitlisted'])
            ->exists();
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
     * the host, a co-host, a club admin/organizer, or venue staff.
     */
    public function manage(User $user, OpenPlaySession $session): bool
    {
        return Contract::canManageOpenPlay($session, (int) $user->id);
    }

    /**
     * User can edit the session's details. Co-hosts run a session but don't set it up.
     */
    public function update(User $user, OpenPlaySession $session): bool
    {
        return Contract::ownsOpenPlay($session, (int) $user->id);
    }

    /**
     * User can publish the session (draft → published) and move it through
     * registration/check-in stages.
     */
    public function publish(User $user, OpenPlaySession $session): bool
    {
        return Contract::canManageOpenPlay($session, (int) $user->id);
    }

    /**
     * User can cancel the session.
     */
    public function cancel(User $user, OpenPlaySession $session): bool
    {
        return Contract::ownsOpenPlay($session, (int) $user->id);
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
        return Contract::canManageOpenPlay($session, (int) $user->id);
    }

    /**
     * User can say a recorded result is wrong if they played the match or
     * scored it.
     */
    public function reportResult(User $user, OpenPlaySession $session, OpenPlayMatch $match): bool
    {
        if ((int) $match->open_play_session_id !== (int) $session->id) {
            return false;
        }

        if ($match->scorer_user_id !== null && (int) $match->scorer_user_id === (int) $user->id) {
            return true;
        }

        return $session->participants()
            ->where('user_id', $user->id)
            ->whereIn('id', $match->allPlayerIds())
            ->exists();
    }

    /**
     * User can delete the session if they are the host and no money has been recorded.
     */
    public function delete(User $user, OpenPlaySession $session): bool
    {
        if (! Contract::ownsOpenPlay($session, (int) $user->id)) {
            return false;
        }

        return ! $session->feePayments()->exists();
    }

    /**
     * User can approve/reject the session if they own or manage the venue.
     */
    public function approve(User $user, OpenPlaySession $session): bool
    {
        return DB::table('tenant_users')
            ->join('roles', 'roles.id', '=', 'tenant_users.role_id')
            ->where('tenant_users.tenant_id', $session->tenant_id)
            ->where('tenant_users.user_id', $user->id)
            ->where('tenant_users.status', 'active')
            ->where(fn ($query) => $query
                ->where('roles.name', 'owner')
                ->orWhere(fn ($staff) => $staff
                    ->where('roles.name', 'staff')
                    ->where('tenant_users.staff_role', 'manager')))
            ->exists();
    }
}
