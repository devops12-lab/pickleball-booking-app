<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An Admin's private note on feedback. Never shown to the person who wrote it.
 */
class FeedbackNote extends Model
{
    protected $fillable = [
        'feedback_id',
        'user_id',
        'body',
    ];

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
