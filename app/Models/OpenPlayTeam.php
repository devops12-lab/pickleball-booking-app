<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A pre-registered partnership (fixed-partner doubles).
 *
 * Teams are created by the organizer before the session starts and are used
 * by the matchmaking engine to keep partners together across rounds.
 */
class OpenPlayTeam extends Model
{
    use HasFactory;

    protected $fillable = [
        'open_play_session_id',
        'open_play_group_id',
        'name',
        'seed',
        'is_playoff_team',
        'status',
        'eliminated_at',
        'version',
    ];

    protected function casts(): array
    {
        return [
            'seed' => 'integer',
            'is_playoff_team' => 'boolean',
            'eliminated_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(OpenPlaySession::class, 'open_play_session_id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(OpenPlayTeamMember::class, 'open_play_team_id');
    }
}
