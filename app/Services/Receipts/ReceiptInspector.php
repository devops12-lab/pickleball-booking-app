<?php

namespace App\Services\Receipts;

use Symfony\Component\Process\Process;

/**
 * Pre-filters an uploaded e-wallet screenshot before it reaches staff.
 *
 * It checks that the bytes really are an image, that the image looks like a
 * screenshot rather than a photograph, and that the text on it belongs to the
 * wallet the booking is paid with. It never approves anything: staff still read
 * every receipt. A pass only keeps junk out of their queue.
 */
class ReceiptInspector
{
    public function __construct(
        private readonly ReceiptTextAnalyzer $analyzer = new ReceiptTextAnalyzer,
    ) {}

    /**
     * @param  string  $dataUrl  The inline `data:image/...;base64,` payload.
     * @param  string  $method  `gcash` or `maya`, as stored on the booking.
     * @param  string|null  $reference  The reference the player typed (may be blank).
     * @param  string  $clientText  The text the player's phone read from the image.
     */
    public function inspect(
        string $dataUrl,
        string $method,
        ?string $reference,
        float $total,
        ?string $payeeName,
        ?string $payeeNumber,
        string $clientText = '',
    ): ReceiptVerdict {
        $binary = $this->decode($dataUrl);

        if ($binary === null) {
            return ReceiptVerdict::fail(
                'not_an_image',
                'That file is not a screenshot we can read. Upload a PNG, JPG or WebP image.',
            );
        }

        $size = @getimagesizefromstring($binary);

        if ($size === false || ! in_array($size['mime'], ['image/png', 'image/jpeg', 'image/webp'], true)) {
            return ReceiptVerdict::fail(
                'not_an_image',
                'That file is not a screenshot we can read. Upload a PNG, JPG or WebP image.',
            );
        }

        $minEdge = (int) config('receipts.min_edge', 480);
        $width = (int) $size[0];
        $height = (int) $size[1];

        if (min($width, $height) < $minEdge) {
            return ReceiptVerdict::fail(
                'too_small',
                'That screenshot is too small to check. Take a fresh one from your wallet app.',
            );
        }

        $ratio = max($width, $height) / max(1, min($width, $height));

        if ($ratio > 3.0) {
            return ReceiptVerdict::fail(
                'not_an_image',
                'That file is not a screenshot we can read. Upload a PNG, JPG or WebP image.',
            );
        }

        if ($this->looksLikePhoto($binary) === true) {
            return ReceiptVerdict::fail(
                'looks_like_photo',
                'That image looks like a photo, not a screenshot. Upload the confirmation screenshot from your wallet app.',
            );
        }

        $text = $this->resolveText($binary, $clientText);

        if ($text === '') {
            return ReceiptVerdict::fail(
                'text_unreadable',
                'We need to read the screenshot before sending it. Refresh CourtFlex and upload the receipt again.',
            );
        }

        $brand = $this->analyzer->brand($text);
        $wallet = $method === 'maya' ? 'Maya' : 'GCash';

        if ($brand !== null && $brand !== $method) {
            $other = $brand === 'maya' ? 'Maya' : 'GCash';

            return ReceiptVerdict::fail(
                'wrong_wallet',
                "This looks like a {$other} receipt, but this booking is paid by {$wallet}. Upload the {$wallet} confirmation.",
                $text,
            );
        }

        if ($brand === null) {
            return ReceiptVerdict::fail(
                'not_a_receipt',
                "We couldn't find a payment confirmation on that screenshot. Upload the one that shows the amount, the reference number and the recipient.",
                $text,
            );
        }

        $reference = $reference !== null ? (string) preg_replace('/\s/', '', $reference) : '';
        $detectedReference = $this->analyzer->reference($text);

        if ($reference !== '') {
            if (! $this->analyzer->containsReference($text, $reference)) {
                return ReceiptVerdict::fail(
                    'reference_not_found',
                    "The reference number isn't on that screenshot. Check the number you typed, or upload the receipt that shows it.",
                    $text,
                    $detectedReference,
                );
            }
        } elseif ($detectedReference === null) {
            return ReceiptVerdict::fail(
                'no_reference',
                "The screenshot doesn't show a reference number. Upload the receipt that shows it.",
                $text,
            );
        }

        $amount = $this->analyzer->primaryAmount($text);

        if ($amount === null) {
            return ReceiptVerdict::fail(
                'not_a_receipt',
                "We couldn't find a payment confirmation on that screenshot. Upload the one that shows the amount, the reference number and the recipient.",
                $text,
                $detectedReference,
            );
        }

        $tolerance = (float) config('receipts.amount_tolerance', 1.00);

        if ($amount < $total - $tolerance) {
            return ReceiptVerdict::fail(
                'amount_mismatch',
                sprintf(
                    'The receipt shows ₱%s, but this booking is ₱%s.',
                    number_format($amount, 2),
                    number_format($total, 2),
                ),
                $text,
                $detectedReference,
                $amount,
            );
        }

        // The three checks that make a page a wallet confirmation are already
        // satisfied here and worth six of the nine points.
        $signals = ['brand', 'amount', 'reference'];
        $score = 6;

        if ($reference !== '') {
            $signals[] = 'reference_match';
        }

        $mentionsPayee = $this->analyzer->mentionsPayee($text, $payeeName, $payeeNumber);

        if ($mentionsPayee) {
            $signals[] = 'payee';
            $score++;
        }

        if ($amount >= $total - $tolerance) {
            $signals[] = 'total_match';
            $score++;
        }

        if ($this->analyzer->hasDateLike($text)) {
            $signals[] = 'dated';
            $score++;
        }

        if ($score < (int) config('receipts.min_score', 6)) {
            return ReceiptVerdict::fail(
                'not_a_receipt',
                "We couldn't find a payment confirmation on that screenshot. Upload the one that shows the amount, the reference number and the recipient.",
                $text,
                $detectedReference,
                $amount,
                $score,
                $signals,
            );
        }

        return ReceiptVerdict::pass($text, $detectedReference, $amount, $score, $signals);
    }

    /**
     * The decoded image bytes, or null when the payload is not a data URL.
     */
    private function decode(string $dataUrl): ?string
    {
        if (preg_match('#^data:image/(?:png|jpe?g|webp);base64,#', $dataUrl, $matches) !== 1) {
            return null;
        }

        $binary = base64_decode(substr($dataUrl, strlen($matches[0])), true);

        if ($binary === false || $binary === '') {
            return null;
        }

        return $binary;
    }

    /**
     * Prefer the server's own OCR when a Tesseract executable is configured;
     * otherwise use the text the app extracted on the phone.
     */
    private function resolveText(string $binary, string $clientText): string
    {
        $tesseract = config('receipts.tesseract_path');

        if (is_string($tesseract) && $tesseract !== '') {
            $serverText = $this->readWithTesseract($tesseract, $binary);

            if ($serverText !== null && trim($serverText) !== '') {
                return $this->clamp($serverText);
            }
        }

        return $this->clamp($clientText);
    }

    private function clamp(string $text): string
    {
        $limit = (int) config('receipts.max_text_length', 8000);

        return mb_substr(trim($text), 0, $limit);
    }

    private function readWithTesseract(string $executable, string $binary): ?string
    {
        if (! is_file($executable)) {
            return null;
        }

        $temporary = tempnam(sys_get_temp_dir(), 'courtflex-receipt');

        if ($temporary === false) {
            return null;
        }

        file_put_contents($temporary, $binary);

        try {
            $process = new Process([$executable, $temporary, 'stdout', '-l', 'eng', '--psm', '6']);
            $process->setTimeout(30);
            $process->run();

            if (! $process->isSuccessful()) {
                return null;
            }

            return $process->getOutput();
        } catch (\Throwable) {
            return null;
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    /**
     * A confirmation screenshot is a flat page with text on it. A photograph of
     * people, a court or a pet is neither flat nor blank, so this cheap check
     * rejects most of them without reading a single character.
     *
     * Null when the GD extension is unavailable, so a missing extension never
     * blocks a legitimate receipt.
     */
    private function looksLikePhoto(string $binary): ?bool
    {
        if (! function_exists('imagecreatefromstring')) {
            return null;
        }

        $image = @imagecreatefromstring($binary);

        if ($image === false) {
            return null;
        }

        $width = imagesx($image);
        $height = imagesy($image);
        $sample = 96;
        $scaled = imagecreatetruecolor($sample, $sample);

        if ($scaled === false) {
            imagedestroy($image);

            return null;
        }

        imagecopyresampled($scaled, $image, 0, 0, 0, 0, $sample, $sample, $width, $height);

        $buckets = [];
        $luminance = [];
        $edges = 0;
        $comparisons = 0;

        for ($y = 0; $y < $sample; $y++) {
            for ($x = 0; $x < $sample; $x++) {
                $rgb = imagecolorat($scaled, $x, $y);
                $red = ($rgb >> 16) & 0xFF;
                $green = ($rgb >> 8) & 0xFF;
                $blue = $rgb & 0xFF;

                $key = intdiv($red, 32).':'.intdiv($green, 32).':'.intdiv($blue, 32);
                $buckets[$key] = ($buckets[$key] ?? 0) + 1;
                $luminance[$y][$x] = (int) round(0.299 * $red + 0.587 * $green + 0.114 * $blue);
            }
        }

        imagedestroy($scaled);
        imagedestroy($image);

        for ($y = 0; $y < $sample; $y++) {
            for ($x = 0; $x < $sample; $x++) {
                if ($x > 0) {
                    $comparisons++;

                    if (abs($luminance[$y][$x] - $luminance[$y][$x - 1]) > 60) {
                        $edges++;
                    }
                }

                if ($y > 0) {
                    $comparisons++;

                    if (abs($luminance[$y][$x] - $luminance[$y - 1][$x]) > 60) {
                        $edges++;
                    }
                }
            }
        }

        $pixels = $sample * $sample;
        $flatness = max($buckets) / $pixels;
        $edgeDensity = $comparisons > 0 ? $edges / $comparisons : 0.0;

        $minFlatness = (float) config('receipts.min_flatness', 0.25);

        return $flatness < $minFlatness || $edgeDensity < 0.005;
    }
}
