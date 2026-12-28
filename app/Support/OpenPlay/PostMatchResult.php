<?php

namespace App\Support\OpenPlay;

/**
 * Value object representing the outcome of post-match processing.
 */
final readonly class PostMatchResult
{
    public const ALREADY_PROCESSED = 'Match already processed.';

    /**
     * @param  bool  $scoreFinalized  Whether the score was finalized.
     * @param  int|null  $winnerSide  0 = Team A, 1 = Team B.
     * @param  bool  $statsUpdated  Whether participant statistics were updated.
     * @param  bool  $courtReleased  Whether the court was released.
     * @param  bool  $queueUpdated  Whether players were returned to the queue.
     * @param  int  $nextMatchesGenerated  Number of next matchups generated.
     * @param  list<string>  $errors  Non-fatal errors from optional steps.
     */
    public function __construct(
        public bool $scoreFinalized,
        public ?int $winnerSide,
        public bool $statsUpdated,
        public bool $courtReleased,
        public bool $queueUpdated,
        public int $nextMatchesGenerated,
        public array $errors = [],
    ) {}

    /**
     * What the host should know about. A repeated result is not a problem.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        return array_values(array_diff($this->errors, [self::ALREADY_PROCESSED]));
    }

    public function isSuccessful(): bool
    {
        return $this->scoreFinalized && $this->statsUpdated;
    }
}
