<?php

namespace App\Services\OpenPlay;

use App\Models\OpenPlaySession;
use App\Models\Tournament;
use App\Support\EventVisibility;
use Illuminate\Support\Str;

/**
 * Handles URL generation, share token management, and QR payload
 * for public live viewing of Open Play sessions.
 */
class ShareService
{
    /**
     * Generate or retrieve the public live URL for a session.
     *
     * The link points at the player app, which serves the live board at
     * `/live/{slug}`; the API lives on a different host.
     */
    public function liveUrl(OpenPlaySession $session): string
    {
        $this->ensureSlug($session);

        return $this->playerUrl("/live/{$session->slug}");
    }

    /**
     * Generate a shareable URL with private access token (for private sessions).
     */
    public function privateUrl(OpenPlaySession $session): string
    {
        $this->ensureSlug($session);
        $this->ensureShareToken($session);

        return $this->playerUrl("/live/{$session->slug}?token={$session->share_token}");
    }

    /**
     * Generate the QR code payload for the session.
     *
     * @return array{url: string|null, visibility: string, access: string, page_url: string|null, slug: string|null, session_id: int}
     */
    public function qrPayload(OpenPlaySession $session): array
    {
        // A private session has no link unless one was shared before.
        $url = match (true) {
            EventVisibility::of($session) === 'public' => $this->liveUrl($session),
            EventVisibility::of($session) === 'unlisted', filled($session->share_token) => $this->privateUrl($session),
            default => null,
        };

        return [
            'url' => $url,
            'visibility' => EventVisibility::of($session),
            'access' => EventVisibility::access($session),
            // The session's own page, where people join.
            'page_url' => match (EventVisibility::access($session)) {
                'public' => $this->playerUrl("/sessions/{$session->id}"),
                'unlisted' => $this->playerUrl("/sessions/{$session->id}?token={$session->share_token}"),
                default => null,
            },
            'slug' => $session->slug,
            'session_id' => $session->id,
        ];
    }

    /**
     * @return array{url: string|null, visibility: string, access: string, page_url: string|null, slug: string}
     */
    public function tournamentPayload(Tournament $tournament): array
    {
        $visibility = EventVisibility::of($tournament);
        $url = $this->playerUrl("/tournaments/{$tournament->slug}");

        return [
            'url' => match ($visibility) {
                'public' => $url,
                'unlisted' => "{$url}?token={$tournament->share_token}",
                default => null,
            },
            'visibility' => $visibility,
            'access' => $visibility,
            'page_url' => match ($visibility) {
                'public' => $url,
                'unlisted' => "{$url}?token={$tournament->share_token}",
                default => null,
            },
            'slug' => (string) $tournament->slug,
        ];
    }

    /**
     * Validate access to a session's public view.
     */
    public function canAccess(OpenPlaySession $session, ?string $token = null): bool
    {
        return EventVisibility::of($session) === 'public'
            || EventVisibility::hasValidToken($session, $token);
    }

    /**
     * Regenerate the share token for a private session.
     */
    public function regenerateToken(OpenPlaySession $session): string
    {
        $session->share_token = Str::random(32);
        $session->save();

        return $session->share_token;
    }

    /**
     * Build an absolute link on the player app.
     */
    private function playerUrl(string $path): string
    {
        $base = rtrim((string) config('app.frontend_url', config('app.url', '')), '/');

        return $base.$path;
    }

    private function ensureSlug(OpenPlaySession $session): void
    {
        if (filled($session->slug)) {
            return;
        }

        $base = Str::slug($session->title ?: 'session');
        $slug = $base.'-'.Str::random(6);

        $session->slug = $slug;
        $session->save();
    }

    private function ensureShareToken(OpenPlaySession $session): void
    {
        if (filled($session->share_token)) {
            return;
        }

        $this->regenerateToken($session);
    }
}
