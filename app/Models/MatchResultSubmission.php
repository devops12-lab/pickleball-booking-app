<?php

namespace App\Models;

use Database\Factories\MatchResultSubmissionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A submitted score that disagreed with the result on record.
 */
class MatchResultSubmission extends Model
{
    /** @use HasFactory<MatchResultSubmissionFactory> */
    use HasFactory;

    /** Waiting for the host to look at it. */
    public const STATUS_PENDING = 'pending';

    /** The host saw this score and recorded a different one. */
    public const STATUS_OVERRIDDEN = 'overridden';

    /** The host changed the result to this score. */
    public const STATUS_APPROVED = 'approved';

    /** The host checked this score and kept the recorded result. */
    public const STATUS_REJECTED = 'rejected';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'open_play_match_id',
        'match_id',
        'submitted_by',
        'score',
        'winner_side',
        'recorded_score',
        'recorded_winner_side',
        'status',
        'reviewed_by',
        'reviewed_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'winner_side' => 'integer',
            'recorded_winner_side' => 'integer',
            'reviewed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<OpenPlayMatch, $this>
     */
    public function openPlayMatch(): BelongsTo
    {
        return $this->belongsTo(OpenPlayMatch::class);
    }

    /**
     * @return BelongsTo<GameMatch, $this>
     */
    public function gameMatch(): BelongsTo
    {
        return $this->belongsTo(GameMatch::class, 'match_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }
}
