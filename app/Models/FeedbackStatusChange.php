<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One step of feedback through new, under review, in progress, resolved and closed.
 */
class FeedbackStatusChange extends Model
{
    protected $fillable = [
        'feedback_id',
        'user_id',
        'from_status',
        'to_status',
    ];

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
