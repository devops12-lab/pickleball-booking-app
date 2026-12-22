<?php

namespace App\Models;

use App\Enums\ParticipantState;
use App\Support\OpenPlay\HasStateMachine;
use BackedEnum;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OpenPlayParticipant extends Model
{
    use HasFactory, HasStateMachine;

    protected $fillable = [
        'open_play_session_id',
        'user_id',
        'payment_id',
        'status',
        'waitlist_position',
        'fee_due',
        'fee_paid',
        'fee_status',
        'queue_state',
        'queue_position',
        'queue_since',
        'games_played',
        'is_member',
        'check_in_status',
        'checked_in_at',
        'participant_state',
        'fairness_score',
        'consecutive_sits',
        'consecutive_games',
        'last_played_at',
        'rest_until',
        'unique_partners_count',
        'unique_opponents_count',
    ];

    protected function casts(): array
    {
        return [
            'fee_due' => 'decimal:2',
            'fee_paid' => 'decimal:2',
            'waitlist_position' => 'integer',
            'games_played' => 'integer',
            'queue_position' => 'integer',
            'queue_since' => 'datetime',
            'is_member' => 'boolean',
            'checked_in_at' => 'datetime',
            'fairness_score' => 'decimal:4',
            'consecutive_sits' => 'integer',
            'consecutive_games' => 'integer',
            'last_played_at' => 'datetime',
            'rest_until' => 'datetime',
            'unique_partners_count' => 'integer',
            'unique_opponents_count' => 'integer',
        ];
    }

    /**
     * Custom accessor/mutator to safely handle null or legacy values
     * before the participant_state column migration has been run.
     */
    protected function participantState(): Attribute
    {
        return Attribute::make(
            get: function (mixed $value) {
                if ($value instanceof ParticipantState) {
                    return $value;
                }
                if ($value === null) {
                    return ParticipantState::fromLegacy(
                        $this->getRawOriginal('status') ?? 'registered',
                        $this->getRawOriginal('queue_state'),
                    );
                }

                return ParticipantState::tryFrom((string) $value)
                    ?? ParticipantState::fromLegacy((string) $value, null);
            },
            set: fn (mixed $value) => $value instanceof ParticipantState
                ? $value->value
                : (string) $value,
        );
    }

    protected function stateColumn(): string
    {
        return 'participant_state';
    }

    protected function stateEnumClass(): string
    {
        return ParticipantState::class;
    }

    /**
     * Keep legacy status and queue_state columns in sync for backward compatibility.
     */
    protected function syncLegacyColumns(BackedEnum $newState): void
    {
        if ($newState instanceof ParticipantState) {
            $this->status = $newState->toLegacyStatus();
            $this->queue_state = $newState->toLegacyQueueState();

            if ($newState === ParticipantState::CheckedIn || $newState === ParticipantState::Waiting) {
                $this->check_in_status = 'checked_in';
                $this->checked_in_at ??= now();
            }
        }
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(OpenPlaySession::class, 'open_play_session_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function teamMembers(): HasMany
    {
        return $this->hasMany(OpenPlayTeamMember::class, 'open_play_participant_id');
    }
}
