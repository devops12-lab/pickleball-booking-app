<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class FileUploadService
{
    /**
     * Resolve the configured upload disk (defaults to config('filesystems.upload_disk')).
     */
    public function getDisk(?string $disk = null): string
    {
        return $disk ?: (string) config('filesystems.upload_disk', env('UPLOADS_DISK', env('FILESYSTEM_DISK', 'public')));
    }

    /**
     * Store an uploaded file safely with a random filename on the configured disk.
     */
    public function upload(UploadedFile $file, string $directory = 'uploads', ?string $disk = null): string
    {
        $targetDisk = $this->getDisk($disk);
        $extension = $file->extension() ?: $file->getClientOriginalExtension() ?: 'bin';
        $safeName = Str::random(40).'.'.$extension;

        return $file->storeAs($directory, $safeName, $targetDisk);
    }

    /**
     * Store an inline `data:image/...;base64,` payload as a file and return its path.
     *
     * Some clients post a picture straight in the JSON body. Keeping it in the
     * database would bloat every response that carries the row, so it is written
     * to the disk instead. Null when the payload is not a supported image.
     */
    public function uploadDataUrl(string $dataUrl, string $directory = 'uploads', ?string $disk = null): ?string
    {
        if (preg_match('#^data:image/(png|jpe?g|webp);base64,#', $dataUrl, $matches) !== 1) {
            return null;
        }

        $binary = base64_decode(substr($dataUrl, strlen($matches[0])), true);

        if ($binary === false || $binary === '') {
            return null;
        }

        $extension = $matches[1] === 'jpeg' ? 'jpg' : $matches[1];
        $temporary = tempnam(sys_get_temp_dir(), 'courtflex-upload');

        if ($temporary === false) {
            return null;
        }

        file_put_contents($temporary, $binary);

        try {
            $file = new UploadedFile($temporary, 'upload.'.$extension, 'image/'.$extension, null, true);

            return $this->upload($file, $directory, $disk);
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    /**
     * Retrieve the public URL for a stored file path on the configured disk.
     */
    public function url(string $path, ?string $disk = null): string
    {
        $targetDisk = $this->getDisk($disk);

        return Storage::disk($targetDisk)->url($path);
    }

    /**
     * Delete a stored file from the configured disk.
     */
    public function delete(?string $path, ?string $disk = null): bool
    {
        if (! $path) {
            return false;
        }

        $targetDisk = $this->getDisk($disk);

        if (Storage::disk($targetDisk)->exists($path)) {
            return Storage::disk($targetDisk)->delete($path);
        }

        return false;
    }

    /**
     * Extract the relative storage path and delete a stored file from an existing URL or path.
     */
    public function deleteFromUrl(?string $urlOrPath, ?string $disk = null): bool
    {
        if (! $urlOrPath) {
            return false;
        }

        $targetDisk = $this->getDisk($disk);
        $path = $this->extractRelativePath($urlOrPath);

        return $this->delete($path, $targetDisk);
    }

    /**
     * Parse relative storage key from a full or relative URL.
     */
    protected function extractRelativePath(string $urlOrPath): string
    {
        if (Str::startsWith($urlOrPath, '/storage/')) {
            return Str::replaceFirst('/storage/', '', $urlOrPath);
        }

        $parsed = parse_url($urlOrPath, PHP_URL_PATH);
        if ($parsed) {
            $trimmed = ltrim($parsed, '/');
            if (Str::startsWith($trimmed, 'storage/')) {
                return Str::replaceFirst('storage/', '', $trimmed);
            }

            return $trimmed;
        }

        return $urlOrPath;
    }
}
