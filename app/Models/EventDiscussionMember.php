<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What one person has read of an event's discussion, and whether they may write. */
class EventDiscussionMember extends Model
{
    protected $fillable = [
        'event_type',
        'event_id',
        'user_id',
        'last_read_id',
        'muted_at',
        'muted_by',
    ];

    protected function casts(): array
    {
        return [
            'last_read_id' => 'integer',
            'muted_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
