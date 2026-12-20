<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A participant's membership in a fixed-partner team.
 */
class OpenPlayTeamMember extends Model
{
    use HasFactory;

    protected $fillable = [
        'open_play_team_id',
        'open_play_participant_id',
    ];

    public function team(): BelongsTo
    {
        return $this->belongsTo(OpenPlayTeam::class, 'open_play_team_id');
    }

    public function participant(): BelongsTo
    {
        return $this->belongsTo(OpenPlayParticipant::class, 'open_play_participant_id');
    }
}
