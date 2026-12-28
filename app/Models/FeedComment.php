<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A comment on a feed post. Replies go one level deep.
 */
class FeedComment extends Model
{
    use HasFactory;

    protected $fillable = [
        'feed_post_id',
        'user_id',
        'parent_id',
        'body',
        'status',
        'hidden_reason',
        'edited_at',
    ];

    protected function casts(): array
    {
        return [
            'edited_at' => 'immutable_datetime',
        ];
    }

    public function post(): BelongsTo
    {
        return $this->belongsTo(FeedPost::class, 'feed_post_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function replies(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('id');
    }
}
