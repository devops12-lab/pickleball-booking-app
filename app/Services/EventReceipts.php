<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Payment screenshots for sessions and tournaments. They sit on the private disk,
 * so the only way to one is an address that checks who is asking.
 */
class EventReceipts
{
    public const DISK = 'local';

    public const DIRECTORY = 'receipts';

    private const MAX_BYTES = 5 * 1024 * 1024;

    /** Text on a tall phone screenshot has to stay readable. */
    private const MAX_SIDE = 2400;

    private const MAX_PIXELS = 40_000_000;

    public function __construct(private readonly FeedImageStore $images, private readonly FileUploadService $files) {}

    /** What is wrong with a receipt before it's stored, or null. */
    public function problem(UploadedFile|string|null $receipt): ?string
    {
        $needed = 'Upload a screenshot of your receipt (PNG, JPG or WebP).';

        if (is_string($receipt)) {
            return match (true) {
                preg_match('#^data:image/(png|jpeg|webp);base64,#', $receipt) !== 1 => $needed,
                strlen($receipt) > 7_000_000 => 'That image is over 5 MB. Use a smaller screenshot.',
                default => null,
            };
        }

        return match (true) {
            $receipt === null => $needed,
            in_array($receipt->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) => 'That image is over 5 MB. Use a smaller screenshot.',
            ! $receipt->isValid() || ! in_array($receipt->getMimeType(), ['image/png', 'image/jpeg', 'image/webp'], true) => $needed,
            $receipt->getSize() > self::MAX_BYTES => 'That image is over 5 MB. Use a smaller screenshot.',
            default => null,
        };
    }

    /**
     * Store the screenshot, redrawn so nothing hidden in the file is kept.
     *
     * @throws RuntimeException When the file isn't a picture after all.
     */
    public function store(UploadedFile|string $receipt): string
    {
        $temporary = null;

        if (is_string($receipt)) {
            $temporary = (string) tempnam(sys_get_temp_dir(), 'courtflex-receipt');
            file_put_contents($temporary, (string) base64_decode(substr($receipt, (int) strpos($receipt, ',') + 1), true));
            $receipt = new UploadedFile($temporary, 'receipt', null, null, true);
        }

        try {
            $size = @getimagesize($receipt->getRealPath());

            if ($size === false || $size[0] * $size[1] > self::MAX_PIXELS) {
                throw new RuntimeException("That image can't be read. Take a new screenshot of your receipt.");
            }

            return $this->images->store($receipt, self::DIRECTORY, self::DISK, self::MAX_SIDE)['path'];
        } finally {
            if ($temporary !== null) {
                @unlink($temporary);
            }
        }
    }

    public function delete(?string $path): void
    {
        $this->files->delete($path, self::DISK);
    }

    /** The picture itself. Older receipts were saved in the row, so both kinds open the same way. */
    public function respond(?string $path, ?string $inline): ?Response
    {
        $headers = [
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'inline; filename="receipt"',
        ];

        if ($path !== null && Storage::disk(self::DISK)->exists($path)) {
            return Storage::disk(self::DISK)->response($path, 'receipt', $headers);
        }

        if ($inline !== null && preg_match('#^data:(image/(?:png|jpeg|webp));base64,(.*)$#s', $inline, $parts) === 1) {
            return response((string) base64_decode($parts[2], true), Response::HTTP_OK, ['Content-Type' => $parts[1], ...$headers]);
        }

        return null;
    }
}
