<?php

namespace App\Events\OpenPlay;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ScoreUpdated implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * @param  array<string, mixed>|null  $state
     */
    public function __construct(
        public readonly int $sessionId,
        public readonly int $matchId,
        public readonly ?array $state = null,
    ) {}

    /**
     * @return list<PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("open-play.{$this->sessionId}"),
        ];
    }

    public function broadcastAs(): string
    {
        return 'score.updated';
    }
}
