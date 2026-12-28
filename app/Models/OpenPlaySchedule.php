<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** The planned rounds of a session, or of one of its skill groups. */
class OpenPlaySchedule extends Model
{
    protected $fillable = [
        'open_play_session_id',
        'open_play_group_id',
        'format',
        'seed',
        'settings',
        'version',
        'created_by',
        'ended_at',
    ];

    protected function casts(): array
    {
        return [
            'seed' => 'integer',
            'settings' => 'array',
            'version' => 'integer',
            'ended_at' => 'datetime',
        ];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(OpenPlaySession::class, 'open_play_session_id');
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(OpenPlayGroup::class, 'open_play_group_id');
    }

    /** In playing order. */
    public function slots(): HasMany
    {
        return $this->hasMany(OpenPlayScheduleMatch::class)->orderBy('round_number')->orderBy('position');
    }
}
