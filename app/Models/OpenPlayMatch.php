<?php

namespace App\Models;

use App\Enums\MatchLifecycleStatus;
use App\Support\OpenPlay\HasStateMachine;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OpenPlayMatch extends Model
{
    use HasStateMachine;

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
        'called_at',
        'queued_next_at',
        'confirmed_at',
        'confirmation_deadline',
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
            'called_at' => 'datetime',
            'queued_next_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'confirmation_deadline' => 'datetime',
        ];
    }

    /**
     * Custom accessor/mutator to handle legacy status values (e.g. 'scheduled')
     * that don't exist in the MatchLifecycleStatus enum.
     */
    protected function status(): Attribute
    {
        return Attribute::make(
            get: fn (mixed $value) => $value instanceof MatchLifecycleStatus
                ? $value
                : MatchLifecycleStatus::fromLegacy((string) ($value ?? 'generated')),
            set: fn (mixed $value) => $value instanceof MatchLifecycleStatus
                ? $value->value
                : (string) $value,
        );
    }

    protected function stateColumn(): string
    {
        return 'status';
    }

    protected function stateEnumClass(): string
    {
        return MatchLifecycleStatus::class;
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

    /**
     * The generic GameMatch record for live scoring integration.
     *
     * @return BelongsTo<GameMatch, $this>
     */
    public function gameMatch(): BelongsTo
    {
        return $this->belongsTo(GameMatch::class, 'match_id');
    }

    /**
     * Get all participant user IDs in this match.
     *
     * @return list<int>
     */
    public function allPlayerIds(): array
    {
        return array_values(array_unique(array_merge(
            array_map('intval', $this->team_a ?? []),
            array_map('intval', $this->team_b ?? []),
        )));
    }
}
