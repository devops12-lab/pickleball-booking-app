<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OpenPlayQualificationSnapshot extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'open_play_session_id',
        'open_play_group_id',
        'frozen_by',
        'tiebreaker_policy',
        'standings_snapshot',
        'qualified_ids',
        'qualify_count',
        'pairing_strategy',
        'frozen_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'tiebreaker_policy' => 'array',
            'standings_snapshot' => 'array',
            'qualified_ids' => 'array',
            'qualify_count' => 'integer',
            'frozen_at' => 'datetime',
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
     * @return BelongsTo<User, $this>
     */
    public function frozenByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'frozen_by');
    }
}
