<?php

namespace App\Services\OpenPlay;

use App\Models\OpenPlaySession;
use App\Services\FeedImageStore;
use Illuminate\Http\UploadedFile;

/** A session's cover photo. Sessions copied from one another share the file. */
class SessionCovers
{
    private const string DIRECTORY = 'open-play/covers';

    public function __construct(private readonly FeedImageStore $images) {}

    public function save(OpenPlaySession $session, UploadedFile $file): void
    {
        $old = $session->cover_path;
        $session->update(['cover_path' => $this->images->store($file, self::DIRECTORY)['path']]);
        $this->discard($old);
    }

    public function clear(OpenPlaySession $session): void
    {
        $old = $session->cover_path;
        $session->update(['cover_path' => null]);
        $this->discard($old);
    }

    /** Delete a cover file once no session shows it. */
    public function discard(?string $path): void
    {
        if ($path !== null && ! OpenPlaySession::query()->where('cover_path', $path)->exists()) {
            $this->images->delete($path);
        }
    }
}
