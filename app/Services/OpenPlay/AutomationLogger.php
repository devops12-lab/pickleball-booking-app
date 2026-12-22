<?php

namespace App\Services\OpenPlay;

use App\Models\OpenPlayAutomationLog;
use App\Models\OpenPlaySession;

class AutomationLogger
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function log(
        OpenPlaySession $session,
        string $action,
        array $payload = [],
        ?int $actorId = null,
    ): OpenPlayAutomationLog {
        return OpenPlayAutomationLog::query()->create([
            'open_play_session_id' => $session->id,
            'actor_id' => $actorId,
            'action' => $action,
            'stage' => $session->competitionStage()->value,
            'payload' => $payload,
            'created_at' => now(),
        ]);
    }

    /**
     * Convenience alias for log() with actorId before payload.
     *
     * @param  array<string, mixed>  $payload
     */
    public function record(
        OpenPlaySession $session,
        string $action,
        ?int $actorId = null,
        array $payload = [],
    ): OpenPlayAutomationLog {
        return $this->log($session, $action, $payload, $actorId);
    }
}
