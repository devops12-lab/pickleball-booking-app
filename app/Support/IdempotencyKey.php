<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * The app sends one key per money form. Seeing it again means the same request
 * was repeated, so the first result stands and no money is recorded twice.
 */
class IdempotencyKey
{
    public static function from(Request $request): ?string
    {
        $key = $request->input('idempotency_key');

        return is_string($key) && trim($key) !== '' ? mb_substr(trim($key), 0, 64) : null;
    }
}
