<?php

namespace App\Events\OpenPlay;

use App\Enums\SessionStatus;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class SessionStateChanged implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public readonly int $sessionId,
        public readonly string $status,
        public readonly string $statusLabel,
        public readonly ?int $actorId = null,
    ) {}

    public static function fromTransition(int $sessionId, SessionStatus $status, ?int $actorId = null): self
    {
        return new self($sessionId, $status->value, $status->label(), $actorId);
    }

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
        return 'session.state_changed';
    }
}
