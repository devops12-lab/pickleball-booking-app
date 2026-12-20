<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OpenPlayDuprSubmission extends Model
{
    protected $fillable = [
        'open_play_match_id',
        'game_match_id',
        'dupr_match_id',
        'status',
        'payload',
        'response',
        'submitted_at',
        'attempts',
        'last_error',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'response' => 'array',
            'submitted_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }

    public function openPlayMatch(): BelongsTo
    {
        return $this->belongsTo(OpenPlayMatch::class);
    }

    public function gameMatch(): BelongsTo
    {
        return $this->belongsTo(GameMatch::class);
    }

    public function isPending(): bool
    {
        return in_array($this->status, ['pending', 'queued'], true);
    }

    public function isRetryable(): bool
    {
        return $this->status === 'failed'
            && $this->attempts < config('dupr.max_retries', 3);
    }
}
