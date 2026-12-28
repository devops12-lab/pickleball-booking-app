<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use RuntimeException;

/**
 * Stores feed photos. Every photo is redrawn, which shrinks it and drops the
 * camera data phones add, such as where it was taken.
 */
class FeedImageStore
{
    public const DIRECTORY = 'feed';

    private const MAX_SIDE = 1600;

    public function __construct(private FileUploadService $files) {}

    /**
     * Redraw a photo without its camera data and store it. Feedback
     * screenshots pass their own directory and the private disk.
     *
     * @return array{path: string, width: int, height: int, size: int, mime: string}
     */
    public function store(UploadedFile $file, string $directory = self::DIRECTORY, ?string $disk = null, int $maxSide = self::MAX_SIDE): array
    {
        $image = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));

        if ($image === false) {
            throw new RuntimeException('The feed photo could not be read.');
        }

        $image = $this->upright($image, $file);
        $scale = min(1, $maxSide / max(imagesx($image), imagesy($image)));
        $width = max(1, (int) round(imagesx($image) * $scale));
        $height = max(1, (int) round(imagesy($image) * $scale));

        // A white base, because JPEG has no transparency.
        $canvas = imagecreatetruecolor($width, $height);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));

        $temporary = tempnam(sys_get_temp_dir(), 'courtflex-feed');

        try {
            $isWebp = function_exists('imagewebp');
            $isSaved = $isWebp ? imagewebp($canvas, $temporary, 80) : imagejpeg($canvas, $temporary, 82);

            if (! $isSaved) {
                throw new RuntimeException('The feed photo could not be saved.');
            }

            $extension = $isWebp ? 'webp' : 'jpg';
            $upload = new UploadedFile($temporary, "photo.{$extension}", $isWebp ? 'image/webp' : 'image/jpeg', null, true);

            return [
                'path' => $this->files->upload($upload, $directory, $disk),
                'width' => $width,
                'height' => $height,
                'size' => (int) filesize($temporary),
                'mime' => $isWebp ? 'image/webp' : 'image/jpeg',
            ];
        } finally {
            @unlink($temporary);
        }
    }

    public function delete(string $path, ?string $disk = null): void
    {
        $this->files->delete($path, $disk);
    }

    /** Phones store portrait photos sideways with a note on how to turn them. */
    private function upright(\GdImage $image, UploadedFile $file): \GdImage
    {
        if (! function_exists('exif_read_data') || $file->getMimeType() !== 'image/jpeg') {
            return $image;
        }

        $degrees = match ((int) (@exif_read_data($file->getRealPath())['Orientation'] ?? 1)) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };

        return $degrees === 0 ? $image : (imagerotate($image, $degrees, 0) ?: $image);
    }
}
