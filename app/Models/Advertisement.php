<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A paid slot on the player home carousel, configured by the Super Admin:
 * a photo, a line of copy and a link.
 */
class Advertisement extends Model
{
    use HasFactory;

    protected $fillable = [
        'title',
        'tagline',
        'body',
        'advertiser',
        'image_path',
        'link_url',
        'cta_label',
        'is_active',
        'sort_order',
        'starts_at',
        'ends_at',
        'created_by',
        'feed_post_id',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort_order' => 'integer',
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
        ];
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function feedPost(): BelongsTo
    {
        return $this->belongsTo(FeedPost::class, 'feed_post_id');
    }

    /** Paused ads and anything outside its window never reaches the player app. */
    public function scopeShowing(Builder $query): Builder
    {
        $now = now();

        return $query
            ->where('is_active', true)
            ->where('starts_at', '<=', $now)
            ->where(fn (Builder $q): Builder => $q
                ->whereNull('ends_at')
                ->orWhere('ends_at', '>', $now));
    }
}
