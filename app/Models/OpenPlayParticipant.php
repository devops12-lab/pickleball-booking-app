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

    /** Not part of the session any more. */
    public const array OUT = ['cancelled', 'declined'];

    /** In the session's list only by asking, or not at all. */
    public const array NOT_IN = ['cancelled', 'declined', 'requested'];

    /** Takes one of the session's spots. */
    public const array SEATED = ['registered', 'checked_in', 'completed'];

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
        'open_play_group_id',
        'group_source',
        'preferred_group_id',
        'event_level',
        'guest_name',
        'invited_by',
        'substitute_for_id',
        'requested_at',
        'decided_at',
        'decided_by',
        'decision_reason',
        'offered_at',
        'offer_expires_at',
        'payment_due_at',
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
            'requested_at' => 'datetime',
            'decided_at' => 'datetime',
            'offered_at' => 'datetime',
            'offer_expires_at' => 'datetime',
            'payment_due_at' => 'datetime',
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

    /** The player's account. A guest gets an unsaved one that only carries their name. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withDefault(function (User $user, self $participant): void {
            $user->setRelation('playerProfile', null)->forceFill([
                'name' => $participant->guest_name,
                'guest_key' => "guest-{$participant->id}",
            ]);
        });
    }

    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    public function isGuest(): bool
    {
        return $this->user_id === null;
    }

    /** What screens use to tell players apart. */
    public function playerKey(): string
    {
        return $this->user_id === null ? "guest-{$this->id}" : (string) $this->user_id;
    }

    /** Who hears about this spot and pays for it: the player, or whoever brought the guest. */
    public function contactId(): ?int
    {
        $id = $this->user_id ?? $this->invited_by;

        return $id === null ? null : (int) $id;
    }

    public function hasOffer(): bool
    {
        return $this->status === 'waitlisted' && $this->offer_expires_at !== null;
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function feePayments(): HasMany
    {
        return $this->hasMany(OpenPlayFeePayment::class, 'open_play_participant_id');
    }

    public function teamMembers(): HasMany
    {
        return $this->hasMany(OpenPlayTeamMember::class, 'open_play_participant_id');
    }
}
