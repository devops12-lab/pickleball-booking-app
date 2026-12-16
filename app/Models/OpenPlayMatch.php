<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OpenPlayMatch extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'open_play_session_id',
        'court_id',
        'match_id',
        'round_number',
        'match_number',
        'court_tier',
        'team_a',
        'team_b',
        'score',
        'winner_side',
        'status',
        'started_at',
        'ended_at',
        'version',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'round_number' => 'integer',
            'match_number' => 'integer',
            'court_tier' => 'integer',
            'team_a' => 'array',
            'team_b' => 'array',
            'winner_side' => 'integer',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<OpenPlaySession, $this>
     */
    public function session(): BelongsTo
    {
        return $this->belongsTo(OpenPlaySession::class, 'open_play_session_id');
    }

    /**
     * @return BelongsTo<Court, $this>
     */
    public function court(): BelongsTo
    {
        return $this->belongsTo(Court::class);
    }
}
