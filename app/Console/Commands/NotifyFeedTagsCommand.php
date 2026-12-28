<?php

namespace App\Console\Commands;

use App\Models\FeedPost;
use App\Services\FeedService;
use Illuminate\Console\Command;

/**
 * Tells tagged people about scheduled posts that have gone live. Posts that
 * go live when saved tell their tags straight away.
 */
class NotifyFeedTagsCommand extends Command
{
    protected $signature = 'feed:notify-tags';

    protected $description = 'Notify people tagged in community feed posts that have gone live';

    public function handle(FeedService $feed): int
    {
        $told = 0;

        FeedPost::query()
            ->live()
            ->whereHas('tags', fn ($query) => $query->whereNull('notified_at'))
            ->orderBy('id')
            ->each(function (FeedPost $post) use ($feed, &$told): void {
                $told += $feed->notifyTags($post);
            });

        $this->info("Notified {$told} tagged ".($told === 1 ? 'person' : 'people').'.');

        return self::SUCCESS;
    }
}
