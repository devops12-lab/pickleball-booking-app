<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One line in the conversation of a session or tournament. */
class EventMessage extends Model
{
    public const KIND_MESSAGE = 'message';

    /** From a host, to everyone in the event. */
    public const KIND_ANNOUNCEMENT = 'announcement';

    /** Written by CourtFlex when the event changes. */
    public const KIND_UPDATE = 'update';

    protected $fillable = [
        'event_type',
        'event_id',
        'user_id',
        'kind',
        'body',
        'status',
        'hidden_reason',
        'hidden_by',
        'dedupe_key',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
