<?php

namespace App\Observers;

use App\Enums\MatchLifecycleStatus;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayQualificationSnapshot;
use App\Models\OpenPlaySession;
use App\Models\Tournament;
use App\Services\Events\EventNotifier;
use App\Services\OrganizerCourtBookings;
use Illuminate\Support\Facades\DB;

/**
 * Tells players about their event and their matches, whichever path made the
 * change: a page, an automatic step, or a phone that was offline.
 */
class EventNoticeObserver
{
    /** Statuses nobody has joined yet, or that are already over. */
    private const array QUIET = ['draft', 'pending_approval', 'rejected', 'cancelled', 'completed'];

    public function __construct(private readonly EventNotifier $notifier) {}

    public function created(OpenPlaySession|Tournament|OpenPlayMatch|OpenPlayQualificationSnapshot $model): void
    {
        match (true) {
            $model instanceof OpenPlayQualificationSnapshot => $this->notifier->qualified($model),
            $model instanceof OpenPlayMatch => $this->match($model),
            default => null,
        };
    }

    public function updated(OpenPlaySession|Tournament|OpenPlayMatch|OpenPlayQualificationSnapshot $model): void
    {
        if ($model instanceof OpenPlayMatch) {
            if ($model->wasChanged(['status', 'court_id', 'queued_next_at'])) {
                $this->match($model);
            }

            return;
        }

        if ($model instanceof OpenPlayQualificationSnapshot) {
            return;
        }

        $status = (string) ($model->getAttributes()['status'] ?? '');

        if ($status === 'cancelled' && $model instanceof OpenPlaySession && $model->getRawOriginal('status') === 'pending_approval') {
            app(OrganizerCourtBookings::class)->tellWithdrawn($model);
        }

        if ($model->wasChanged('status')) {
            match ($status) {
                'cancelled' => $this->notifier->cancelled($model),
                'completed' => $this->notifier->completed($model),
                'check_in_open' => $model instanceof OpenPlaySession ? $this->notifier->checkInOpen($model) : null,
                default => null,
            };
        }

        if (! in_array($status, self::QUIET, true)
            && $model->wasChanged(['starts_at', 'tenant_id', 'venue_mode'])
            && $model->starts_at?->isFuture()) {
            // Once everything is saved: a place outside CourtFlex is stored after the event.
            DB::afterCommit(fn () => $this->notifier->changed($model->fresh() ?? $model));
        }
    }

    public function deleted(OpenPlaySession|Tournament|OpenPlayMatch|OpenPlayQualificationSnapshot $model): void
    {
        if ($model instanceof OpenPlaySession && $model->getRawOriginal('status') === 'pending_approval') {
            app(OrganizerCourtBookings::class)->tellWithdrawn($model);
        }
    }

    private function match(OpenPlayMatch $match): void
    {
        if ($match->status === MatchLifecycleStatus::Completed) {
            $this->notifier->finished($match);

            return;
        }

        if ($match->court_id === null) {
            return;
        }

        if (in_array($match->status, [MatchLifecycleStatus::Called, MatchLifecycleStatus::CourtAssigned, MatchLifecycleStatus::Ready], true)) {
            $this->notifier->called($match);
        } elseif ($match->queued_next_at !== null && in_array($match->status, [MatchLifecycleStatus::Generated, MatchLifecycleStatus::Reserved], true)) {
            $this->notifier->next($match);
        }
    }
}
