<?php

namespace App\Models;

use App\Support\FeeRecipient;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TournamentFeePayment extends Model
{
    protected $fillable = [
        'tournament_id',
        'tournament_participant_id',
        'payer_id',
        'beneficiary_type',
        'beneficiary_id',
        'amount',
        'currency',
        'method',
        'status',
        'reference_number',
        'received_by',
        'received_at',
        'idempotency_key',
    ];

    protected static function booted(): void
    {
        // Every payment keeps the host it was paid to, even if the event changes.
        static::creating(function (self $payment): void {
            if ($payment->beneficiary_type === null && $payment->tournament !== null) {
                $payment->fill(FeeRecipient::forTournament($payment->tournament));
            }
        });
    }

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'received_at' => 'datetime',
        ];
    }

    public function tournament(): BelongsTo
    {
        return $this->belongsTo(Tournament::class);
    }

    public function participant(): BelongsTo
    {
        return $this->belongsTo(TournamentParticipant::class, 'tournament_participant_id');
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'payer_id');
    }

    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(TournamentFeeRefund::class);
    }
}
