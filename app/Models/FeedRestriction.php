<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Stops someone posting and commenting until it ends or an admin lifts it.
 */
class FeedRestriction extends Model
{
    protected $fillable = [
        'user_id',
        'reason',
        'ends_at',
        'created_by',
        'lifted_at',
        'lifted_by',
    ];

    protected function casts(): array
    {
        return [
            'ends_at' => 'immutable_datetime',
            'lifted_at' => 'immutable_datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query
            ->whereNull('lifted_at')
            ->where(fn (Builder $q): Builder => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()));
    }
}
