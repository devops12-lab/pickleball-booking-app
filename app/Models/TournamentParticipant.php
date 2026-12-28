<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int|null $club_id
 */
class TournamentParticipant extends Model
{
    use HasFactory;

    protected $fillable = [
        'tournament_id',
        'tournament_category_id',
        'user_id',
        'club_id',
        'partner_id',
        'team_name',
        'payment_id',
        'seed',
        'rating',
        'status',
        'fee_due',
        'payment_method',
        'payment_reference',
        'payment_receipt_url',
        'payment_receipt_path',
        'payment_status',
    ];

    /** Where the app opens this entry's receipt, behind sign-in. */
    public function receiptUrl(): ?string
    {
        return $this->payment_receipt_path === null && $this->payment_receipt_url === null
            ? null
            : "/tournaments/{$this->tournament_id}/entries/{$this->id}/receipt";
    }

    protected function casts(): array
    {
        return [
            'seed' => 'integer',
            'rating' => 'integer',
            'fee_due' => 'decimal:2',
        ];
    }

    public function tournament(): BelongsTo
    {
        return $this->belongsTo(Tournament::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(TournamentCategory::class, 'tournament_category_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function partner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'partner_id');
    }

    public function club(): BelongsTo
    {
        return $this->belongsTo(Club::class);
    }

    public function feePayments(): HasMany
    {
        return $this->hasMany(TournamentFeePayment::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }
}
