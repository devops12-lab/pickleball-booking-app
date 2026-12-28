<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A photo on a feed post, already resized and stripped of its camera data.
 */
class FeedPostImage extends Model
{
    protected $fillable = [
        'feed_post_id',
        'path',
        'width',
        'height',
        'position',
    ];

    protected function casts(): array
    {
        return [
            'width' => 'integer',
            'height' => 'integer',
            'position' => 'integer',
        ];
    }
}
