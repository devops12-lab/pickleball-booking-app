<?php

namespace App\Jobs;

use App\Models\OpenPlayMatch;
use App\Services\OpenPlay\DuprService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SubmitDuprMatch implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries;

    public int $backoff;

    public function __construct(
        public readonly int $matchId,
    ) {
        $this->tries = config('dupr.max_retries', 3);
        $this->backoff = config('dupr.retry_delay', 60);
        $this->queue = 'dupr';
    }

    public function handle(DuprService $service): void
    {
        $match = OpenPlayMatch::query()->find($this->matchId);

        if ($match === null) {
            return;
        }

        if (! $service->isEligible($match)) {
            return;
        }

        $submission = $service->submit($match);

        if ($submission->isRetryable()) {
            $this->release($this->backoff * $this->attempts());
        }
    }

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        return ['dupr', 'match:'.$this->matchId];
    }
}
