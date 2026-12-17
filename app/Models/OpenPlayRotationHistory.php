<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OpenPlayRotationHistory extends Model
{
    protected $table = 'open_play_rotation_history';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'open_play_session_id',
        'participant_a_id',
        'participant_b_id',
        'relation_type',
        'times_played',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'participant_a_id' => 'integer',
            'participant_b_id' => 'integer',
            'times_played' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<OpenPlaySession, $this>
     */
    public function session(): BelongsTo
    {
        return $this->belongsTo(OpenPlaySession::class, 'open_play_session_id');
    }
}
