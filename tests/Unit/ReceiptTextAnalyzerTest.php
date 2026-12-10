<?php

use App\Services\Receipts\ReceiptTextAnalyzer;

beforeEach(function (): void {
    $this->analyzer = new ReceiptTextAnalyzer;
});

test('reads the brand, amount and reference from a GCash confirmation', function (): void {
    $text = <<<'TEXT'
    GCash
    Express Send
    You sent PHP 500.00 to JUAN DELA CRUZ
    09171234567
    Ref No. 1234567890123
    Jan 5, 2026 3:42 PM
    TEXT;

    expect($this->analyzer->brand($text))->toBe('gcash')
        ->and($this->analyzer->reference($text))->toBe('1234567890123')
        ->and($this->analyzer->primaryAmount($text))->toBe(500.0)
        ->and($this->analyzer->containsReference($text, '1234567890123'))->toBeTrue()
        ->and($this->analyzer->mentionsPayee($text, 'JUAN DELA CRUZ', '09171234567'))->toBeTrue()
        ->and($this->analyzer->hasDateLike($text))->toBeTrue();
});

test('reads the grouped reference Maya prints', function (): void {
    $text = <<<'TEXT'
    MAYA
    You sent ₱500.00
    Reference No. 1234 5678 9012 3456
    Recipient: JUAN DELA CRUZ
    09/12/2026 15:42
    TEXT;

    expect($this->analyzer->brand($text))->toBe('maya')
        ->and($this->analyzer->reference($text))->toBe('1234567890123456')
        ->and($this->analyzer->primaryAmount($text))->toBe(500.0);
});

test('matches a typed reference despite OCR swapping letters for digits', function (): void {
    $text = 'GCASH Ref No. 1234S6789O123 PHP 500.00';

    expect($this->analyzer->containsReference($text, '1234567890123'))->toBeTrue()
        ->and($this->analyzer->containsReference($text, '9999999999999'))->toBeFalse();
});

test('a chat message is not a wallet receipt', function (): void {
    $text = 'Hey! Are we still playing tomorrow at 6pm? Bring the paddles.';

    expect($this->analyzer->brand($text))->toBeNull()
        ->and($this->analyzer->reference($text))->toBeNull()
        ->and($this->analyzer->amounts($text))->toBe([])
        ->and($this->analyzer->hasDateLike($text))->toBeFalse();
});

test('a food delivery receipt has an amount but no wallet', function (): void {
    $text = 'Your order total: PHP 780.00. Delivered by Rider Juan. Order #12345678.';

    expect($this->analyzer->brand($text))->toBeNull()
        ->and($this->analyzer->primaryAmount($text))->toBe(780.0);
});

test('empty text yields nothing to match', function (): void {
    expect($this->analyzer->brand(''))->toBeNull()
        ->and($this->analyzer->reference(''))->toBeNull()
        ->and($this->analyzer->primaryAmount(''))->toBeNull()
        ->and($this->analyzer->containsReference('', '1234567890123'))->toBeFalse();
});
