<?php

namespace App\Services\Receipts;

use Illuminate\Support\Str;

/**
 * Reads the text lifted from a GCash or Maya confirmation screenshot.
 *
 * The text itself is produced on the player's phone (or by the server when a
 * Tesseract executable is configured). Nothing here talks to a network service,
 * so the same rules run in tests and in production without an API key.
 */
class ReceiptTextAnalyzer
{
    /**
     * Digits OCR commonly swaps for letters. Applied before comparing the
     * reference the player typed with the one printed on the receipt.
     */
    private const CONFUSIONS = [
        'O' => '0',
        'Q' => '0',
        'I' => '1',
        'L' => '1',
        'S' => '5',
        'B' => '8',
        'Z' => '2',
    ];

    /**
     * Normalise text for matching: uppercase, no accents, one line of spaces.
     */
    public function normalize(string $text): string
    {
        $text = Str::ascii($text);
        $text = str_replace(["\u{00A0}", "\u{2013}", "\u{2014}", "\u{2212}"], [' ', '-', '-', '-'], $text);
        $text = mb_strtoupper($text, 'UTF-8');
        $text = preg_replace('/[ \t]+/', ' ', $text) ?? $text;

        return trim($text);
    }

    /**
     * Which wallet the screenshot belongs to. Null when neither name appears,
     * which usually means the image is not a wallet confirmation at all.
     */
    public function brand(string $text): ?string
    {
        $normalized = $this->normalize($text);

        if (preg_match('/\bG[\s\-]?CASH\b/', $normalized) === 1) {
            return 'gcash';
        }

        if (preg_match('/\b(?:PAY\s?)?MAYA\b/', $normalized) === 1) {
            return 'maya';
        }

        return null;
    }

    /**
     * Every peso amount on the receipt, in order of appearance. The repeated
     * copy on some receipts is de-duplicated so the total is not counted twice.
     *
     * @return list<float>
     */
    public function amounts(string $text): array
    {
        $normalized = $this->normalize($text);
        $found = [];

        $pattern = '/(?:PHP|P|₱)\s*(\d{1,3}(?:,\d{3})*(?:\.\d{1,2})?|\d+(?:\.\d{1,2})?)/u';

        if (preg_match_all($pattern, $normalized, $matches) > 0) {
            foreach ($matches[1] as $raw) {
                $found[] = (float) str_replace(',', '', $raw);
            }
        }

        $labelled = '/(?:AMOUNT|TOTAL|SENT|PAID|TRANSFERRED)\s*:?\s*(?:PHP|P|₱)?\s*(\d{1,3}(?:,\d{3})*(?:\.\d{1,2})?|\d+(?:\.\d{1,2})?)/u';

        if (preg_match_all($labelled, $normalized, $matches) > 0) {
            foreach ($matches[1] as $raw) {
                $found[] = (float) str_replace(',', '', $raw);
            }
        }

        $amounts = [];

        foreach ($found as $amount) {
            if ($amount > 0.0) {
                $amounts[] = $amount;
            }
        }

        return array_values(array_unique($amounts));
    }

    /**
     * The reference number printed on the receipt, using the layouts the two
     * wallets use. Falls back to the longest unlabelled digit run on the page.
     */
    public function reference(string $text): ?string
    {
        $normalized = $this->normalize($text);

        $patterns = [
            // Maya prints the reference in groups: 1234 5678 9012 3456.
            '/\bREF(?:ERENCE)?\s*(?:NO\.?|NUMBER|#)?\s*:?\s*(\d{4}[\s\-]\d{4}[\s\-]\d{4}[\s\-]\d{4})/u',
            // "Ref No. 1234567890123", "Reference Number: ABC123456".
            '/\bREF(?:ERENCE)?\s*(?:NO\.?|NUMBER|#)?\s*:?\s*([A-Z0-9][A-Z0-9\-]{5,29})\b/u',
            // The 13-digit GCash confirmation number on its own line.
            '/\b(\d{13})\b/',
            // The same Maya grouping when the label is missing.
            '/\b(\d{4}[\s\-]\d{4}[\s\-]\d{4}[\s\-]\d{4})\b/',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $normalized, $matches) === 1) {
                $candidate = $this->cleanReference($matches[1]);

                if ($candidate !== '') {
                    return $candidate;
                }
            }
        }

        // Last resort: the longest run of digits that is not the amount paid.
        if (preg_match_all('/\b(\d{6,24})\b/', $normalized, $matches) > 0) {
            $amounts = $this->amounts($text);
            $candidates = array_filter(
                $matches[1],
                fn (string $value): bool => ! in_array((float) $value, $amounts, true),
            );

            if ($candidates !== []) {
                usort($candidates, fn (string $a, string $b): int => strlen($b) <=> strlen($a));

                return $candidates[0];
            }
        }

        return null;
    }

    /**
     * Does the receipt text carry the reference the player typed? Tolerates the
     * letter/digit swaps OCR makes, so "1O34S6789O12" still matches.
     */
    public function containsReference(string $text, string $typed): bool
    {
        $needle = $this->fold($typed);

        if ($needle === '') {
            return false;
        }

        return str_contains($this->fold($text), $needle);
    }

    /**
     * Does the screenshot name the venue's receiving account? A wallet receipt
     * always shows who was paid; a random screenshot usually does not.
     */
    public function mentionsPayee(string $text, ?string $name, ?string $number): bool
    {
        $normalized = $this->normalize($text);

        if ($number !== null && $number !== '') {
            $digits = $this->fold($number);
            $tail = mb_substr($digits, -4);

            if (mb_strlen($tail) === 4 && str_contains($this->fold($normalized), $tail)) {
                return true;
            }
        }

        if ($name === null || $name === '') {
            return false;
        }

        foreach (preg_split('/\s+/', $this->normalize($name)) ?: [] as $token) {
            if (mb_strlen($token) >= 4 && str_contains($normalized, $token)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A date or a time stamp, which every confirmation carries.
     */
    public function hasDateLike(string $text): bool
    {
        $normalized = $this->normalize($text);

        if (preg_match('/\b\d{1,2}:\d{2}(?::\d{2})?\s*(?:AM|PM)?\b/', $normalized) === 1) {
            return true;
        }

        return preg_match(
            '/\b(?:JAN|FEB|MAR|APR|MAY|JUN|JUL|AUG|SEP|OCT|NOV|DEC)[A-Z]*\.?\s+\d{1,2}\b/',
            $normalized,
        ) === 1;
    }

    /**
     * The amount that should be compared with the booking total: the largest
     * value that is not itself the reference number.
     */
    public function primaryAmount(string $text): ?float
    {
        $amounts = $this->amounts($text);

        if ($amounts === []) {
            return null;
        }

        return max($amounts);
    }

    /**
     * Letters, digits and dashes only, for comparisons.
     */
    private function cleanReference(string $value): string
    {
        return (string) preg_replace('/[^A-Z0-9\-]/', '', $this->normalize($value));
    }

    /**
     * Fold a value into digits so OCR confusions compare equal.
     */
    private function fold(string $value): string
    {
        $value = (string) preg_replace('/[^A-Z0-9]/', '', $this->normalize($value));

        return strtr($value, self::CONFUSIONS);
    }
}
