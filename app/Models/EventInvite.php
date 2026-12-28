<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Someone who may open and join an event that isn't open to everyone.
 */
class EventInvite extends Model
{
    /** The host picked this person. */
    public const SOURCE_INVITE = 'invite';

    /** They opened the event's link. It only counts while the event is link-only. */
    public const SOURCE_LINK = 'link';

    protected $fillable = [
        'event_type',
        'event_id',
        'user_id',
        'source',
        'invited_by',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }
}
