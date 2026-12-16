<?php

namespace App\Http\Controllers;

use App\Models\OpenPlaySession;
use App\Models\Tournament;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Server-rendered Open Graph & Twitter Card metadata pages for social sharing
 * previews (Facebook, X/Twitter, WhatsApp, Discord), redirecting browsers to
 * the live SPA bracket viewer.
 */
class PublicBracketShareController extends Controller
{
    public function tournament(Request $request, string $slug): Response
    {
        $tournament = Tournament::query()->with(['tenant'])->where('slug', $slug)->first();
        if ($tournament === null || ($tournament->getAttributes()['visibility'] ?? 'public') === 'private') {
            abort(404);
        }

        $visibility = (string) ($tournament->getAttributes()['visibility'] ?? 'public');
        $token = (string) $request->query('token', '');
        if ($visibility === 'unlisted' && ! hash_equals((string) ($tournament->getAttributes()['share_token'] ?? ''), $token)) {
            abort(403);
        }

        $base = (string) config('brackets.public_url', 'http://localhost:5174');
        $targetUrl = "{$base}/tournaments/{$tournament->slug}/bracket".($token !== '' ? "?token={$token}" : '');
        $title = "{$tournament->name} — Live Bracket | CourtFlex";
        $venueName = $tournament->tenant?->name ?? 'CourtFlex Venue';
        $date = $tournament->starts_at?->format('M j, Y') ?? '';
        $description = trim("Follow live tournament brackets, scores, and standings at {$venueName}".($date !== '' ? " ({$date})" : '').'.');
        $image = $tournament->banner_image ?: "{$base}/icons/icon-512.png";

        return $this->renderOgHtml($title, $description, $image, $targetUrl);
    }

    public function openPlay(Request $request, string $slug): Response
    {
        $session = OpenPlaySession::query()->with(['tenant'])->where('slug', $slug)->first();
        if ($session === null || ($session->getAttributes()['visibility'] ?? 'private') === 'private') {
            abort(404);
        }

        $visibility = (string) ($session->getAttributes()['visibility'] ?? 'private');
        $token = (string) $request->query('token', '');
        if ($visibility === 'unlisted' && ! hash_equals((string) ($session->getAttributes()['share_token'] ?? ''), $token)) {
            abort(403);
        }

        $base = (string) config('brackets.public_url', 'http://localhost:5174');
        $targetUrl = "{$base}/open-play/{$slug}/matches".($token !== '' ? "?token={$token}" : '');
        $title = "{$session->title} — Live Open Play Matches | CourtFlex";
        $venueName = $session->tenant?->name ?? 'CourtFlex Venue';
        $date = $session->starts_at?->format('M j, Y') ?? '';
        $description = trim("Live court assignments, match scores, and rotation queue at {$venueName}".($date !== '' ? " ({$date})" : '').'.');
        $image = "{$base}/icons/icon-512.png";

        return $this->renderOgHtml($title, $description, $image, $targetUrl);
    }

    private function renderOgHtml(string $title, string $description, string $image, string $targetUrl): Response
    {
        $t = e($title);
        $d = e($description);
        $img = e($image);
        $url = e($targetUrl);

        $html = <<<HTML
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8" />
  <title>{$t}</title>
  <meta name="description" content="{$d}" />
  <meta property="og:type" content="website" />
  <meta property="og:title" content="{$t}" />
  <meta property="og:description" content="{$d}" />
  <meta property="og:image" content="{$img}" />
  <meta property="og:url" content="{$url}" />
  <meta name="twitter:card" content="summary_large_image" />
  <meta name="twitter:title" content="{$t}" />
  <meta name="twitter:description" content="{$d}" />
  <meta name="twitter:image" content="{$img}" />
  <meta http-equiv="refresh" content="0;url={$url}" />
</head>
<body>
  <p>Redirecting to <a href="{$url}">{$t}</a>…</p>
</body>
</html>
HTML;

        return response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }
}
