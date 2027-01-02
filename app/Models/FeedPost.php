<?php

namespace App\Models;

use App\Models\Traits\HasPublicAddress;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A post on the community feed. CourtFlex administrators write them; anyone
 * signed in can react, comment and share. Older posts may name a person,
 * venue or club as the author.
 *
 * A published post is live from `published_at` (scheduled until then) until
 * `expires_at`. Drafts, hidden and archived posts are never live.
 */
class FeedPost extends Model
{
    use HasFactory, HasPublicAddress, SoftDeletes;

    /** @var list<string> */
    public const CATEGORIES = [
        'community', 'court_ad', 'open_play', 'tournament', 'event', 'club_update', 'promo',
        'announcement', 'advertisement', 'system_advisory', 'featured_club',
    ];

    /** @var list<string> */
    public const STATUSES = ['draft', 'published', 'hidden', 'archived'];

    /** @var list<string> */
    public const REACTIONS = ['like', 'love', 'celebrate', 'support'];

    protected $fillable = [
        'user_id',
        'author_type',
        'author_id',
        'category',
        'title',
        'body',
        'visibility',
        'status',
        'venue_id',
        'court_id',
        'event_type',
        'event_id',
        'cta_label',
        'cta_url',
        'is_sponsored',
        'is_pinned',
        'priority',
        'published_at',
        'expires_at',
        'edited_at',
        'hidden_reason',
    ];

    protected function casts(): array
    {
        return [
            'reactions_count' => 'integer',
            'comments_count' => 'integer',
            'shares_count' => 'integer',
            'is_sponsored' => 'boolean',
            'is_pinned' => 'boolean',
            'priority' => 'integer',
            'published_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'edited_at' => 'immutable_datetime',
        ];
    }

    /**
     * Published and inside its time window.
     *
     * @param  Builder<FeedPost>  $query
     * @return Builder<FeedPost>
     */
    public function scopeLive(Builder $query): Builder
    {
        $now = now();

        return $query
            ->where('feed_posts.status', 'published')
            ->where(fn (Builder $q): Builder => $q->whereNull('feed_posts.published_at')->orWhere('feed_posts.published_at', '<=', $now))
            ->where(fn (Builder $q): Builder => $q->whereNull('feed_posts.expires_at')->orWhere('feed_posts.expires_at', '>', $now));
    }

    public function isLive(): bool
    {
        return $this->status === 'published'
            && ($this->published_at === null || $this->published_at->lessThanOrEqualTo(now()))
            && ($this->expires_at === null || $this->expires_at->greaterThan(now()));
    }

    /** What administrators see: the stored status, with scheduled and expired spelled out. */
    public function displayStatus(): string
    {
        if ($this->status !== 'published') {
            return (string) $this->status;
        }

        return match (true) {
            $this->published_at !== null && $this->published_at->greaterThan(now()) => 'scheduled',
            $this->expires_at !== null && $this->expires_at->lessThanOrEqualTo(now()) => 'expired',
            default => 'published',
        };
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function venue(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'venue_id');
    }

    public function court(): BelongsTo
    {
        return $this->belongsTo(Court::class);
    }

    public function authorVenue(): BelongsTo
    {
        return $this->belongsTo(Tenant::class, 'author_id');
    }

    public function authorClub(): BelongsTo
    {
        return $this->belongsTo(Club::class, 'author_id');
    }

    public function images(): HasMany
    {
        return $this->hasMany(FeedPostImage::class)->orderBy('position');
    }

    public function comments(): HasMany
    {
        return $this->hasMany(FeedComment::class);
    }

    public function reactions(): HasMany
    {
        return $this->hasMany(FeedReaction::class);
    }

    public function tags(): HasMany
    {
        return $this->hasMany(FeedPostTag::class)->orderBy('id');
    }

    public function advertisement(): HasOne
    {
        return $this->hasOne(Advertisement::class, 'feed_post_id');
    }

    public static function publicSection(): string
    {
        return '/feed';
    }

    public static function publicAddressColumn(): string
    {
        return 'public_id';
    }

    public function newPublicAddress(): string
    {
        return self::randomAddress('pst');
    }
}
