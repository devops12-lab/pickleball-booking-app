<?php

namespace App\Models;

use Database\Factories\UmpireAssignmentFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An umpire on one court for one open play session or tournament. It lasts
 * until the event ends or a host removes or replaces the umpire.
 */
class UmpireAssignment extends Model
{
    /** @use HasFactory<UmpireAssignmentFactory> */
    use HasFactory;

    public const EVENT_OPEN_PLAY = 'open_play';

    public const EVENT_TOURNAMENT = 'tournament';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_ENDED = 'ended';

    public const ENDED_REMOVED = 'removed';

    public const ENDED_REPLACED = 'replaced';

    public const ENDED_COMPLETED = 'event_completed';

    public const ENDED_CANCELLED = 'event_cancelled';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'event_type',
        'event_id',
        'court_id',
        'user_id',
        'assigned_by',
        'ended_by',
        'status',
        'end_reason',
        'started_at',
        'ended_at',
        'active_key',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'event_id' => 'integer',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public static function eventTypeOf(OpenPlaySession|Tournament $event): string
    {
        return $event instanceof Tournament ? self::EVENT_TOURNAMENT : self::EVENT_OPEN_PLAY;
    }

    /**
     * @param  Builder<UmpireAssignment>  $query
     */
    public function scopeForEvent(Builder $query, OpenPlaySession|Tournament $event): void
    {
        $query->where('event_type', self::eventTypeOf($event))->where('event_id', $event->id);
    }

    /**
     * @param  Builder<UmpireAssignment>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('status', self::STATUS_ACTIVE);
    }

    /**
     * The session or tournament, or null when it was deleted.
     */
    public function event(): OpenPlaySession|Tournament|null
    {
        return $this->event_type === self::EVENT_TOURNAMENT
            ? Tournament::query()->find($this->event_id)
            : OpenPlaySession::query()->find($this->event_id);
    }

    /**
     * @return BelongsTo<Court, $this>
     */
    public function court(): BelongsTo
    {
        return $this->belongsTo(Court::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function umpire(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function assigner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }
}
