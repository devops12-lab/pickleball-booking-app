<?php

namespace App\Models;

use App\Support\PersonName;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class PlayerProfile extends Model
{
    use HasFactory;

    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $fillable = [
        'user_id',
        'display_name',
        'in_game_name',
        'skill_level',
        'bio',
        'play_formats',
        'preferred_times',
        'visibility',
        'avatar_style',
        'avatar_frame',
        'dupr_id',
        'location_verified',
        'barangay_id',
        'onboarded_at',
    ];

    protected function casts(): array
    {
        return [
            'play_formats' => 'array',
            'preferred_times' => 'array',
            'location_verified' => 'boolean',
            'onboarded_at' => 'datetime',
        ];
    }

    /**
     * The display name as people see it: every word starts with a capital. The stored text is kept as typed.
     */
    protected function displayName(): Attribute
    {
        return Attribute::make(get: fn (?string $value): ?string => $value === null ? null : PersonName::display($value));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function barangay(): BelongsTo
    {
        return $this->belongsTo(GeoLocation::class, 'barangay_id');
    }

    public function statistic(): HasOne
    {
        return $this->hasOne(PlayerStatistic::class, 'user_id', 'user_id');
    }
}
