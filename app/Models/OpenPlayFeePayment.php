<?php

namespace App\Models;

use App\Support\FeeRecipient;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OpenPlayFeePayment extends Model
{
    protected $fillable = [
        'open_play_session_id',
        'open_play_participant_id',
        'kind',
        'payer_id',
        'beneficiary_type',
        'beneficiary_id',
        'amount',
        'currency',
        'method',
        'status',
        'reference_number',
        'receipt_url',
        'receipt_path',
        'rejection_reason',
        'received_by',
        'received_at',
        'idempotency_key',
    ];

    protected static function booted(): void
    {
        // Every payment keeps the host it was paid to, even if the session changes.
        static::creating(function (self $payment): void {
            if ($payment->beneficiary_type === null && $payment->session !== null) {
                $payment->fill(FeeRecipient::forSession($payment->session, (string) $payment->kind));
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

    public function session(): BelongsTo
    {
        return $this->belongsTo(OpenPlaySession::class, 'open_play_session_id');
    }

    public function participant(): BelongsTo
    {
        return $this->belongsTo(OpenPlayParticipant::class, 'open_play_participant_id');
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
        return $this->hasMany(OpenPlayFeeRefund::class);
    }
}
