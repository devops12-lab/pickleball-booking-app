<?php

namespace App\Models;

use Database\Factories\OfflineEventHoldFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The one device that runs an event while it may be offline.
 */
class OfflineEventHold extends Model
{
    /** @use HasFactory<OfflineEventHoldFactory> */
    use HasFactory;

    public const EVENT_OPEN_PLAY = 'open_play';

    public const EVENT_TOURNAMENT = 'tournament';

    public const ENDED_RELEASED = 'released';

    public const ENDED_TAKEN_OVER = 'taken_over';

    protected $fillable = [
        'event_type',
        'event_id',
        'user_id',
        'device_id',
        'device_label',
        'expires_at',
        'released_at',
        'end_reason',
        'ended_by',
        'active_key',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'released_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Live holds: not released and not past their expiry. */
    public function scopeLive(Builder $query): void
    {
        $query->whereNull('released_at')->where('expires_at', '>', now());
    }

    public static function activeKey(string $eventType, int $eventId): string
    {
        return "{$eventType}:{$eventId}";
    }
}
