<?php

namespace App\Services\Receipts;

/**
 * What the automated check made of one uploaded receipt. It never approves a
 * booking: a pass only means the screenshot looks like the wallet's own
 * confirmation and can go to staff, who still read it before confirming.
 */
final class ReceiptVerdict
{
    /**
     * @param  array<int, string>  $signals  The checks that matched, for the staff view.
     */
    private function __construct(
        public readonly bool $passed,
        public readonly ?string $code,
        public readonly ?string $message,
        public readonly string $text,
        public readonly ?string $detectedReference,
        public readonly ?float $amount,
        public readonly int $score,
        public readonly array $signals,
    ) {}

    /**
     * @param  array<int, string>  $signals
     */
    public static function pass(
        string $text,
        ?string $detectedReference,
        ?float $amount,
        int $score,
        array $signals,
    ): self {
        return new self(true, null, null, $text, $detectedReference, $amount, $score, $signals);
    }

    /**
     * @param  array<int, string>  $signals
     */
    public static function fail(
        string $code,
        string $message,
        string $text = '',
        ?string $detectedReference = null,
        ?float $amount = null,
        int $score = 0,
        array $signals = [],
    ): self {
        return new self(false, $code, $message, $text, $detectedReference, $amount, $score, $signals);
    }

    public function failed(): bool
    {
        return ! $this->passed;
    }

    /**
     * The record staff see next to the screenshot. The text itself is stored in
     * its own column, so it is not repeated here.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'status' => $this->passed ? 'passed' : 'failed',
            'code' => $this->code,
            'score' => $this->score,
            'signals' => $this->signals,
            'detected_reference' => $this->detectedReference,
            'amount' => $this->amount,
        ];
    }
}
