<?php

namespace App\Support;

use App\Models\User;
use App\Support\Compat\Contract;

/**
 * How a player appears to people who aren't in the event.
 *
 * Someone who limited their profile keeps their place on the board, but only
 * with a first name: no photo and nothing to open.
 */
final class PublicPlayer
{
    public static function isOpen(?User $user): bool
    {
        return $user !== null && $user->exists && ($user->playerProfile?->visibility ?? 'public') === 'public';
    }

    /**
     * @param  bool  $isTrusted  The viewer runs the event or is this player.
     * @return array{id: string, public_path: string|null, name: string, avatar_url: string|null, avatar_style: string|null, avatar_frame: string|null, profile_open: bool}
     */
    public static function card(?User $user, bool $isTrusted = false): array
    {
        $isOpen = self::isOpen($user);
        $id = (string) ($user?->id ?? $user?->guest_key ?? '');

        if (! $isOpen && ! $isTrusted) {
            return [
                'id' => $id,
                'public_path' => null,
                'name' => self::firstName($user),
                'avatar_url' => null,
                'avatar_style' => null,
                'avatar_frame' => null,
                'profile_open' => false,
            ];
        }

        return [
            'id' => $id,
            'public_path' => $isOpen ? $user->publicPath() : null,
            'name' => (string) ($user?->name ?? 'Player'),
            'avatar_url' => Contract::avatarUrl($user?->avatar),
            'avatar_style' => Contract::normalizeGender($user?->gender),
            'avatar_frame' => $user?->playerProfile?->avatar_frame,
            'profile_open' => $isOpen,
        ];
    }

    private static function firstName(?User $user): string
    {
        $first = preg_split('/\s+/', trim((string) $user?->name))[0] ?? '';

        return $first !== '' ? $first : 'Player';
    }
}
