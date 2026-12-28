<?php

namespace App\Services\Events;

use App\Jobs\TellEventPeople;
use App\Models\Court;
use App\Models\EventMessage;
use App\Models\OpenPlayGroup;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlayQualificationSnapshot;
use App\Models\OpenPlaySession;
use App\Models\Tournament;
use App\Models\User;
use App\Support\Compat\NotificationService;
use App\Support\Events\EventRef;
use App\Support\EventVisibility;
use Illuminate\Support\Collection;

/**
 * Tells players what changed in their event. Every notice has a key, so the
 * same change is announced once, however often it is saved or replayed.
 */
class EventNotifier
{
    public function invited(OpenPlaySession|Tournament $event, int $userId, User $by): void
    {
        NotificationService::notifyOnce(
            "event-invite:{$this->key($event)}:{$userId}",
            $userId,
            EventRef::category($event),
            'event_invite',
            "{$by->name} invited you to ".EventRef::name($event),
            EventRef::whenAndWhere($event).'. Open it to join.',
            EventRef::link($event),
            EventRef::about($event),
        );
    }

    public function changed(OpenPlaySession|Tournament $event): void
    {
        $stamp = "{$event->starts_at?->getTimestamp()}:{$event->ends_at?->getTimestamp()}:{$event->tenant_id}";
        $body = 'It is now '.EventRef::whenAndWhere($event).'.';
        $this->record($event, "changed:{$stamp}", 'The time or place changed. '.$body);
        $this->tell($event, "event-changed:{$this->key($event)}:{$stamp}", 'event_changed', EventRef::name($event).' has changed', $body);
    }

    public function cancelled(OpenPlaySession|Tournament $event): void
    {
        $reason = trim((string) ($event instanceof Tournament ? $event->cancel_reason : $event->status_reason));
        $this->record($event, 'cancelled', 'This event was cancelled.'.($reason === '' ? '' : " Reason: {$reason}"));
        $this->tell(
            $event,
            "event-cancelled:{$this->key($event)}",
            'event_cancelled',
            EventRef::name($event).' was cancelled',
            ($reason === '' ? 'The host cancelled it.' : "Reason: {$reason}").' If you paid, ask the host about your refund.',
        );
    }

    public function completed(OpenPlaySession|Tournament $event): void
    {
        $this->record($event, 'completed', 'This event is finished. The final report is ready.');
        $this->tell(
            $event,
            "event-completed:{$this->key($event)}",
            'event_completed',
            EventRef::name($event).' is finished',
            'See the final standings and every result.',
            EventRef::link($event).'/report',
        );
    }

    public function checkInOpen(OpenPlaySession $session): void
    {
        $this->tell(
            $session,
            "open-play-check-in:{$session->id}",
            'open_play_check_in',
            "Check-in is open for {$session->title}",
            'Check in when you arrive so the host knows you can play.',
            only: OpenPlayParticipant::query()
                ->where('open_play_session_id', $session->id)
                ->where('status', 'registered')
                ->whereNull('checked_in_at')
                ->get(['user_id', 'invited_by'])
                ->map(fn (OpenPlayParticipant $row): ?int => $row->contactId())
                ->filter()
                ->unique()
                ->values()
                ->all(),
        );
    }

    public function announced(OpenPlaySession|Tournament $event, EventMessage $message, User $by): void
    {
        $this->tell(
            $event,
            "event-message:{$message->id}",
            'event_announcement',
            "{$by->name} posted in ".EventRef::name($event),
            str($message->body)->squish()->limit(160)->toString(),
            EventRef::link($event).'?discussion=1',
            except: (int) $by->id,
        );
    }

    /** The match has a court, so its players go there now. */
    public function called(OpenPlayMatch $match): void
    {
        $this->tellPlayers($match, "open-play-called:{$match->id}:{$match->court_id}", 'open_play_court', fn (string $court): string => "You're on {$court}", 'Go to your court now.');
    }

    /** The match waits for the one still being played on its court. */
    public function next(OpenPlayMatch $match): void
    {
        $this->tellPlayers($match, "open-play-next:{$match->id}:{$match->court_id}", 'open_play_next', fn (string $court): string => "You're next on {$court}", 'Stay close. Your match starts when this one ends.');
    }

    public function finished(OpenPlayMatch $match): void
    {
        $session = OpenPlaySession::query()->find($match->open_play_session_id);

        if ($session === null || $match->winner_side === null || $match->is_bye) {
            return;
        }

        $winners = array_map('intval', ((int) $match->winner_side === 0 ? $match->team_a : $match->team_b) ?? []);

        foreach ($this->players($match) as $player) {
            NotificationService::notifyOnce(
                "open-play-result:{$match->id}",
                (int) $player->user_id,
                'matches',
                'open_play_result',
                in_array((int) $player->id, $winners, true) ? 'You won your match' : 'Your match is finished',
                (filled($match->score) ? "{$match->score}, " : '').$session->title.'.',
                "/sessions/{$session->id}",
                $this->aboutMatch($match),
            );
        }
    }

    public function qualified(OpenPlayQualificationSnapshot $snapshot): void
    {
        $session = OpenPlaySession::query()->find($snapshot->open_play_session_id);
        $group = $snapshot->open_play_group_id === null ? null : OpenPlayGroup::query()->find($snapshot->open_play_group_id);

        if ($session === null) {
            return;
        }

        OpenPlayParticipant::query()
            ->whereIn('id', (array) $snapshot->qualified_ids)
            ->whereNotNull('user_id')
            ->get()
            ->each(fn (OpenPlayParticipant $player) => NotificationService::notifyOnce(
                'open-play-qualified:'.$session->id.':'.($snapshot->open_play_group_id ?? 0),
                (int) $player->user_id,
                'matches',
                'open_play_qualified',
                "You're in the playoffs",
                "You qualified in {$session->title}".($group === null ? '' : " ({$group->name})").'. Stay close for your next match.',
                "/sessions/{$session->id}",
                EventRef::about($session),
            ));
    }

    /**
     * @param  callable(string): string  $title
     */
    private function tellPlayers(OpenPlayMatch $match, string $key, string $type, callable $title, string $end): void
    {
        $session = OpenPlaySession::query()->find($match->open_play_session_id);
        $court = $match->court_id === null ? null : Court::query()->find($match->court_id);

        if ($session === null || $court === null) {
            return;
        }

        foreach ($this->players($match) as $player) {
            NotificationService::notifyOnce(
                $key,
                (int) $player->user_id,
                'matches',
                $type,
                $title((string) $court->name),
                "{$session->title}. {$end}",
                "/sessions/{$session->id}",
                $this->aboutMatch($match),
            );
        }
    }

    /**
     * Players with an account. A guest hears it from whoever brought them.
     *
     * @return Collection<int, OpenPlayParticipant>
     */
    private function players(OpenPlayMatch $match): Collection
    {
        return OpenPlayParticipant::query()
            ->whereIn('id', $match->allPlayerIds())
            ->whereNotNull('user_id')
            ->get();
    }

    /**
     * @return array<string, string>
     */
    private function aboutMatch(OpenPlayMatch $match): array
    {
        return array_filter([
            'event_type' => 'open_play',
            'event_id' => (string) $match->open_play_session_id,
            'match_id' => (string) $match->id,
            'court_id' => $match->court_id === null ? null : (string) $match->court_id,
        ], fn (?string $id): bool => $id !== null);
    }

    /** A line in the event's discussion, for anyone who opens it later. */
    private function record(OpenPlaySession|Tournament $event, string $what, string $body): void
    {
        EventMessage::query()->firstOrCreate(
            ['dedupe_key' => "{$this->key($event)}:{$what}"],
            [
                'event_type' => EventVisibility::typeOf($event),
                'event_id' => $event->id,
                'kind' => EventMessage::KIND_UPDATE,
                'body' => $body,
            ],
        );
    }

    /**
     * @param  list<int>|null  $only
     */
    private function tell(
        OpenPlaySession|Tournament $event,
        string $key,
        string $type,
        string $title,
        string $body,
        ?string $link = null,
        ?int $except = null,
        ?array $only = null,
    ): void {
        // Whoever made the change already knows.
        $except ??= auth()->id();
        $people = array_values(array_filter(
            $only ?? EventRef::playerIds($event),
            fn (int $id): bool => $id !== (int) $except,
        ));

        if ($people === []) {
            return;
        }

        TellEventPeople::dispatch($key, $people, EventRef::category($event), $type, $title, $body, $link ?? EventRef::link($event), EventRef::about($event));
    }

    private function key(OpenPlaySession|Tournament $event): string
    {
        return EventVisibility::typeOf($event).":{$event->id}";
    }
}
