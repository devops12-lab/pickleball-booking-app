<?php

namespace App\Events\OpenPlay;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class MatchGenerated implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * @param  list<int>  $teamA
     * @param  list<int>  $teamB
     * @param  list<array<string, mixed>>  $warnings
     */
    public function __construct(
        public readonly int $sessionId,
        public readonly int $matchId,
        public readonly array $teamA,
        public readonly array $teamB,
        public readonly ?int $courtId,
        public readonly array $warnings = [],
    ) {}

    /**
     * @return list<Channel>
     */
    public function broadcastOn(): array
    {
        return [
            new Channel("open-play.{$this->sessionId}"),
        ];
    }

    public function broadcastAs(): string
    {
        return 'match.generated';
    }
}
