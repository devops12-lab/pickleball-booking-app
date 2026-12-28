<?php

namespace App\Http\Controllers;

use App\Models\NotificationPreference;
use App\Models\User;
use App\Support\Compat\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The "Stop emails like this" link in emails sent by notification settings.
 * The link is signed, so it works without signing in and only for the
 * person it was sent to. Mail apps' one-click unsubscribe POSTs to it.
 */
class EmailUnsubscribeController extends Controller
{
    /** @var array<string, string> */
    private const LABELS = [
        'matches' => 'match',
        'tournaments' => 'tournament',
        'bookings' => 'booking',
        'clubs' => 'club and open play',
        'friends' => 'comment and reply',
        'platform' => 'CourtFlex news and mention',
    ];

    public function __invoke(Request $request, User $user, string $category): Response
    {
        abort_unless(in_array($category, NotificationService::CATEGORIES, true), 404);

        $current = NotificationService::preferences((int) $user->id)[$category];
        NotificationPreference::query()->updateOrCreate(
            ['user_id' => $user->id, 'category' => $category],
            ['in_app' => $current['in_app'], 'email' => false],
        );

        if ($request->isMethod('post')) {
            return response('Unsubscribed.', 200, ['Content-Type' => 'text/plain; charset=utf-8']);
        }

        return response()->view('mail.unsubscribed', [
            'what' => self::LABELS[$category],
            'settingsUrl' => rtrim((string) config('app.frontend_url'), '/').'/me/notifications',
        ]);
    }
}
