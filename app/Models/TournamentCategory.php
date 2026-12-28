<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A category of a tournament. With a format it is a division: it takes its own
 * entries and has its own draw, standings and champion.
 */
class TournamentCategory extends Model
{
    use HasFactory;

    protected $fillable = [
        'tournament_id',
        'name',
        'division',
        'skill_level',
        'sort_order',
        'match_type',
        'gender_rule',
        'levels',
        'min_rating',
        'max_rating',
        'format',
        'pools',
        'capacity',
        'entry_fee',
        'game',
        'grand_final_reset',
        'status',
        'cancel_reason',
        'champion_participant_id',
        'runner_up_participant_id',
        'third_place_participant_id',
    ];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'levels' => 'array',
            'min_rating' => 'integer',
            'max_rating' => 'integer',
            'pools' => 'integer',
            'capacity' => 'integer',
            'entry_fee' => 'decimal:2',
            'game' => 'array',
            'grand_final_reset' => 'boolean',
            'champion_participant_id' => 'integer',
            'runner_up_participant_id' => 'integer',
            'third_place_participant_id' => 'integer',
        ];
    }

    public function tournament(): BelongsTo
    {
        return $this->belongsTo(Tournament::class);
    }

    public function participants(): HasMany
    {
        return $this->hasMany(TournamentParticipant::class);
    }

    public function matches(): HasMany
    {
        return $this->hasMany(TournamentMatch::class);
    }
}
