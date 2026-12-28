<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One person reacting to one post.
 */
class FeedReaction extends Model
{
    protected $fillable = [
        'feed_post_id',
        'user_id',
        'type',
    ];
}
