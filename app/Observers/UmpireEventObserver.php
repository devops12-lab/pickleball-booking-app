<?php

namespace App\Observers;

use App\Models\OpenPlaySession;
use App\Models\Tournament;
use App\Models\UmpireAssignment;
use App\Services\UmpireAssignmentManager;

/**
 * Ends umpire assignments with their session or tournament, whichever path
 * ended it, and tells umpires when the event moves to another time.
 */
class UmpireEventObserver
{
    public function __construct(private readonly UmpireAssignmentManager $umpires) {}

    public function updated(OpenPlaySession|Tournament $event): void
    {
        if ($event->wasChanged('status')) {
            $reason = $this->umpires->endReasonFor($event);

            if ($reason !== null) {
                $this->umpires->endForEvent($event, $reason);

                return;
            }
        }

        if ($event->wasChanged('starts_at')) {
            $this->umpires->announceNewTime($event);
        }
    }

    public function deleted(OpenPlaySession|Tournament $event): void
    {
        $this->umpires->endForEvent($event, UmpireAssignment::ENDED_CANCELLED);
    }
}
