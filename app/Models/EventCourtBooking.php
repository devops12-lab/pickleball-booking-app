<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A court booking that an outside organizer's session or tournament is played on.
 */
class EventCourtBooking extends Model
{
    public const OPEN_PLAY = 'open_play';

    public const TOURNAMENT = 'tournament';

    protected $fillable = [
        'event_type',
        'event_id',
        'booking_id',
        'court_id',
        'ended_at',
    ];

    protected function casts(): array
    {
        return [
            'ended_at' => 'datetime',
        ];
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function court(): BelongsTo
    {
        return $this->belongsTo(Court::class);
    }

    public function event(): OpenPlaySession|Tournament|null
    {
        return $this->event_type === self::TOURNAMENT
            ? Tournament::query()->find($this->event_id)
            : OpenPlaySession::query()->find($this->event_id);
    }

    public static function typeOf(OpenPlaySession|Tournament $event): string
    {
        return $event instanceof Tournament ? self::TOURNAMENT : self::OPEN_PLAY;
    }
}
