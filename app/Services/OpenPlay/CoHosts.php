<?php

namespace App\Services\OpenPlay;

use App\Models\OpenPlaySession;
use App\Models\User;
use App\Services\AuditLogService;
use App\Support\Compat\NotificationService;
use Illuminate\Validation\ValidationException;

/**
 * People the host trusts to run a session: check-in, the queue, courts and scores.
 * The setup, the money and cancelling stay with the host.
 */
class CoHosts
{
    public const int MAX = 10;

    public function __construct(private readonly AuditLogService $auditLog) {}

    /**
     * @param  list<int>  $userIds
     */
    public function add(OpenPlaySession $session, array $userIds, User $actor): void
    {
        $current = $session->cohosts()->pluck('users.id')->map(fn ($id): int => (int) $id)->all();
        $new = array_values(array_diff(array_unique(array_map('intval', $userIds)), $current, [(int) $session->host_id]));

        if ($new === []) {
            return;
        }

        if (count($current) + count($new) > self::MAX) {
            throw ValidationException::withMessages(['co_host_ids' => 'A session can have up to '.self::MAX.' co-hosts.']);
        }

        $people = User::query()->whereKey($new)->where('account_status', 'active')->whereHas('playerProfile')->get();

        if ($people->count() !== count($new)) {
            throw ValidationException::withMessages(['co_host_ids' => 'Choose people with an active CourtFlex account.']);
        }

        $session->cohosts()->attach($people->modelKeys(), ['added_by' => $actor->id]);
        $session->unsetRelation('cohosts');

        foreach ($people as $person) {
            NotificationService::notify(
                (int) $person->id,
                'clubs',
                'open_play_cohost_added',
                "You're a co-host",
                "{$actor->name} asked you to help run {$session->title}.",
                "/sessions/{$session->id}",
            );
        }

        $this->auditLog->log('open_play.cohosts.added', $session, (int) $session->tenant_id, $actor, null, ['user_ids' => $people->modelKeys()]);
    }

    public function remove(OpenPlaySession $session, int $userId, User $actor): void
    {
        if ($session->cohosts()->detach($userId) === 0) {
            return;
        }

        $session->unsetRelation('cohosts');
        $this->auditLog->log('open_play.cohosts.removed', $session, (int) $session->tenant_id, $actor, ['user_ids' => [$userId]]);
    }
}
