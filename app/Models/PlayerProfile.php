<?php

namespace App\Models;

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
