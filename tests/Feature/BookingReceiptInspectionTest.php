<?php

use App\Models\Booking;
use App\Models\BookingReceipt;
use App\Models\Court;
use App\Models\Facility;
use App\Models\PlayerProfile;
use App\Models\Tenant;
use App\Models\TenantPaymentMethod;
use App\Models\User;
use App\Models\VenueProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

const ONE_PIXEL_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

const GCASH_TEXT = <<<'TEXT'
GCash
Express Send
You sent PHP 500.00 to JUAN DELA CRUZ
09171234567
Ref No. 1234567890123
Jan 5, 2026 3:42 PM
TEXT;

const MAYA_TEXT = <<<'TEXT'
MAYA
You sent ₱500.00
Reference No. 1234 5678 9012 3456
Recipient: JUAN DELA CRUZ
09/12/2026 15:42
TEXT;

/**
 * A screenshot-shaped PNG: a flat white page with text-like bars. Big enough
 * for the size check, flat enough not to look like a photograph.
 */
function receiptScreenshot(int $width = 600, int $height = 800): string
{
    $image = imagecreatetruecolor($width, $height);
    imagefill($image, 0, 0, imagecolorallocate($image, 255, 255, 255));
    $ink = imagecolorallocate($image, 20, 20, 20);

    for ($line = 0; $line < 20; $line++) {
        $y = 40 + $line * 30;
        $right = 40 + (int) (($width - 80) * (($line % 5) + 1) / 6);
        imagefilledrectangle($image, 40, $y, $right, $y + 8, $ink);
    }

    ob_start();
    imagepng($image);
    $binary = (string) ob_get_clean();
    imagedestroy($image);

    return 'data:image/png;base64,'.base64_encode($binary);
}

beforeEach(function (): void {
    Storage::fake(config('filesystems.upload_disk', 'public'));

    $this->tenant = Tenant::create([
        'name' => 'Receipt Test Club',
        'slug' => 'receipt-test-club',
        'business_email' => 'receipts@courtflex.test',
        'status' => 'active',
    ]);

    $facility = Facility::create([
        'tenant_id' => $this->tenant->id,
        'name' => 'Receipt Arena',
        'slug' => 'receipt-arena',
        'address' => '1 Receipt St',
        'city' => 'Manila',
        'is_active' => true,
    ]);

    $this->court = Court::create([
        'tenant_id' => $this->tenant->id,
        'facility_id' => $facility->id,
        'name' => 'Court 1',
        'hourly_rate' => 500,
        'is_active' => true,
    ]);

    VenueProfile::create([
        'tenant_id' => $this->tenant->id,
        'address' => '1 Receipt St',
        'city' => 'Manila',
        'province' => 'Metro Manila',
        'latitude' => 14.6,
        'longitude' => 121.0,
        'timezone' => 'Asia/Manila',
        'status' => 'active',
        'settings' => ['allow_online_booking' => true],
    ]);

    TenantPaymentMethod::create([
        'tenant_id' => $this->tenant->id,
        'name' => 'GCash',
        'type' => 'gcash',
        'account_name' => 'JUAN DELA CRUZ',
        'account_number' => '09171234567',
        'is_active' => true,
        'sort_order' => 1,
    ]);

    $this->player = User::create([
        'name' => 'Player',
        'email' => 'receipt-player@courtflex.test',
        'password' => Hash::make('Password123!'),
        'account_status' => 'active',
        'email_verified_at' => now(),
    ]);

    PlayerProfile::create(['user_id' => $this->player->id, 'display_name' => 'Player']);

    $this->booking = Booking::create([
        'tenant_id' => $this->tenant->id,
        'court_id' => $this->court->id,
        'user_id' => $this->player->id,
        'created_by' => $this->player->id,
        'booking_reference' => 'BK-RCPT01',
        'starts_at' => now()->addDays(2),
        'ends_at' => now()->addDays(2)->addHour(),
        'total_amount' => 500.00,
        'status' => 'pending',
        'source' => 'player_app',
        'payment_method' => 'gcash',
        'hold_expires_at' => now()->addMinutes(30),
    ]);

    $this->sendReceipt = fn (array $payload) => $this->actingAs($this->player)
        ->postJson("/api/v1/bookings/{$this->booking->id}/receipt", $payload);
});

test('a matching GCash screenshot is accepted and the inspection is stored', function (): void {
    $response = ($this->sendReceipt)([
        'receipt' => receiptScreenshot(),
        'reference_number' => '1234567890123',
        'receipt_text' => GCASH_TEXT,
    ]);

    $response->assertOk()->assertJsonPath('success', true);

    $receipt = BookingReceipt::query()->firstOrFail();

    expect($receipt->reference_number)->toBe('1234567890123')
        ->and($receipt->status)->toBe('in_review')
        ->and($receipt->receipt_text)->toContain('GCash')
        ->and($receipt->inspection['status'])->toBe('passed')
        ->and($receipt->inspection['score'])->toBe(9)
        ->and($receipt->inspection['detected_reference'])->toBe('1234567890123')
        ->and((float) $receipt->inspection['amount'])->toBe(500.0);

    expect(Storage::disk(config('filesystems.upload_disk', 'public'))->allFiles('receipts/bookings'))->toHaveCount(1);
});

test('a blank reference is filled from the screenshot', function (): void {
    ($this->sendReceipt)([
        'receipt' => receiptScreenshot(),
        'reference_number' => '',
        'receipt_text' => GCASH_TEXT,
    ])->assertOk();

    expect(BookingReceipt::query()->value('reference_number'))->toBe('1234567890123');
});

test('a Maya receipt is refused on a GCash booking', function (): void {
    ($this->sendReceipt)([
        'receipt' => receiptScreenshot(),
        'reference_number' => '1234567890123456',
        'receipt_text' => MAYA_TEXT,
    ])->assertStatus(422)
        ->assertJsonPath('success', false)
        ->assertJsonPath('errors.receipt.0', fn (string $message) => str_contains($message, 'Maya receipt'));

    expect(BookingReceipt::query()->count())->toBe(0);
});

test('a screenshot that is not a wallet confirmation is refused', function (): void {
    ($this->sendReceipt)([
        'receipt' => receiptScreenshot(),
        'reference_number' => '1234567890123',
        'receipt_text' => 'Hey! Are we still playing tomorrow at 6pm? Bring the paddles.',
    ])->assertStatus(422)
        ->assertJsonPath('errors.receipt.0', fn (string $message) => str_contains($message, 'payment confirmation'));

    expect(BookingReceipt::query()->count())->toBe(0)
        ->and(Storage::disk(config('filesystems.upload_disk', 'public'))->allFiles('receipts/bookings'))->toBe([]);
});

test('an image with no readable text is refused', function (): void {
    ($this->sendReceipt)([
        'receipt' => receiptScreenshot(),
        'reference_number' => '1234567890123',
        'receipt_text' => '',
    ])->assertStatus(422)
        ->assertJsonPath('errors.receipt.0', fn (string $message) => str_contains($message, 'We need to read'));
});

test('a tiny image is refused before any text is considered', function (): void {
    ($this->sendReceipt)([
        'receipt' => 'data:image/png;base64,'.ONE_PIXEL_PNG,
        'reference_number' => '1234567890123',
        'receipt_text' => GCASH_TEXT,
    ])->assertStatus(422)
        ->assertJsonPath('errors.receipt.0', fn (string $message) => str_contains($message, 'too small'));
});

test('a receipt under the booking total is refused', function (): void {
    $text = str_replace('PHP 500.00', 'PHP 300.00', GCASH_TEXT);

    ($this->sendReceipt)([
        'receipt' => receiptScreenshot(),
        'reference_number' => '1234567890123',
        'receipt_text' => $text,
    ])->assertStatus(422)
        ->assertJsonPath('errors.receipt.0', fn (string $message) => str_contains($message, '300.00'));
});

test('a typed reference that is not on the screenshot is refused', function (): void {
    ($this->sendReceipt)([
        'receipt' => receiptScreenshot(),
        'reference_number' => '9998887776665',
        'receipt_text' => GCASH_TEXT,
    ])->assertStatus(422)
        ->assertJsonPath('errors.receipt.0', fn (string $message) => str_contains($message, "isn't on that screenshot"));
});
