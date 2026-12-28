<?php

namespace App\Models;

use App\Enums\CourtAllocationStatus;
use App\Support\OpenPlay\HasStateMachine;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OpenPlayCourtAllocation extends Model
{
    use HasFactory, HasStateMachine;

    protected $fillable = [
        'open_play_session_id',
        'court_id',
        'status',
        'hold_status',
        'hold_reason',
        'current_match_id',
        'scoring_mode',
        'scorer_user_id',
        'scorer_tag',
        'reserved_at',
        'assigned_at',
        'released_at',
        'version',
    ];

    protected function casts(): array
    {
        return [
            'status' => CourtAllocationStatus::class,
            'hold_status' => CourtAllocationStatus::class,
            'reserved_at' => 'datetime',
            'assigned_at' => 'datetime',
            'released_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    protected function stateColumn(): string
    {
        return 'status';
    }

    protected function stateEnumClass(): string
    {
        return CourtAllocationStatus::class;
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(OpenPlaySession::class, 'open_play_session_id');
    }

    public function court(): BelongsTo
    {
        return $this->belongsTo(Court::class);
    }

    public function currentMatch(): BelongsTo
    {
        return $this->belongsTo(OpenPlayMatch::class, 'current_match_id');
    }

    public function scorerUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'scorer_user_id');
    }
}
