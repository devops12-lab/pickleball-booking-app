<?php

namespace App\Models;

use App\Enums\MatchLifecycleStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One planned match. The official match is linked once it goes to a court. */
class OpenPlayScheduleMatch extends Model
{
    protected $fillable = [
        'open_play_schedule_id',
        'round_number',
        'position',
        'court_id',
        'team_a',
        'team_b',
        'open_play_match_id',
        'skipped_at',
    ];

    protected function casts(): array
    {
        return [
            'round_number' => 'integer',
            'position' => 'integer',
            'court_id' => 'integer',
            'team_a' => 'array',
            'team_b' => 'array',
            'skipped_at' => 'datetime',
        ];
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(OpenPlaySchedule::class, 'open_play_schedule_id');
    }

    public function match(): BelongsTo
    {
        return $this->belongsTo(OpenPlayMatch::class, 'open_play_match_id');
    }

    /** @return list<int> */
    public function playerIds(): array
    {
        return array_map('intval', [...$this->team_a, ...$this->team_b]);
    }

    /** planned, skipped, live or done. A cancelled match counts as skipped. */
    public function state(): string
    {
        return match (true) {
            $this->match !== null => match ($this->match->status) {
                MatchLifecycleStatus::Completed => 'done',
                MatchLifecycleStatus::Cancelled, MatchLifecycleStatus::Voided => 'skipped',
                default => 'live',
            },
            $this->skipped_at !== null => 'skipped',
            default => 'planned',
        };
    }
}
