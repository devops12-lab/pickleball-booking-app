<?php

namespace App\Jobs;

use App\Support\Compat\NotificationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * One notice to many people of an event. Each person gets it once, so running
 * the job again only reaches those it missed.
 */
class TellEventPeople implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    /**
     * @param  list<int>  $userIds
     * @param  array<string, string>  $about
     */
    public function __construct(
        public readonly string $key,
        public readonly array $userIds,
        public readonly string $category,
        public readonly string $type,
        public readonly string $title,
        public readonly string $body,
        public readonly string $link,
        public readonly array $about,
    ) {
        // Nobody hears about a change that wasn't saved.
        $this->afterCommit();
    }

    public function handle(): void
    {
        foreach ($this->userIds as $userId) {
            NotificationService::notifyOnce($this->key, $userId, $this->category, $this->type, $this->title, $this->body, $this->link, $this->about);
        }
    }
}
