<?php

namespace App\Domain\PublicLab\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;

/** An anonymous visitor: a random browser cookie, stored only as a keyed hash (no account, IP or name). */
final class Visitor
{
    public const COOKIE = 'tg_lab_visitor';

    public static function id(Request $request): string
    {
        $raw = (string) $request->cookie(self::COOKIE);
        if (! Str::isUuid($raw)) {
            $raw = (string) Str::uuid();
            Cookie::queue(Cookie::make(self::COOKIE, $raw, 60 * 24 * 730, null, null, null, true, false, 'Lax'));
            $request->cookies->set(self::COOKIE, $raw);
        }

        return hash_hmac('sha256', $raw, (string) config('app.key'));
    }
}
