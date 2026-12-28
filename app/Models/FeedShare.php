<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One person sharing one post. Only the first share counts.
 */
class FeedShare extends Model
{
    /** @var list<string> */
    public const CHANNELS = ['copy_link', 'native', 'facebook', 'messenger', 'x', 'whatsapp', 'email'];

    protected $fillable = [
        'feed_post_id',
        'user_id',
        'channel',
    ];
}
