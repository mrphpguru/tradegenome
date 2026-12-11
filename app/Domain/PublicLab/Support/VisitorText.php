<?php

namespace App\Domain\PublicLab\Support;

/**
 * Wave 1 moderation for what visitors type (doc 111 §3.2 / §6): no links, group invites or contact details in a note,
 * so nothing on the lab can carry tips or promote a paid group. Requests carry their one public link separately.
 */
final class VisitorText
{
    private const BLOCKED = '~(https?://|www\.|t\.me|wa\.me|chat\.whatsapp|telegram|discord\.gg|@[a-z0-9_]{3,}|\+?\d[\d\s-]{8,}\d)~i';

    public static function allowed(string $text): bool
    {
        return ! preg_match(self::BLOCKED, $text);
    }

    public static function clean(?string $text, int $max): ?string
    {
        $text = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $text)) ?? '');

        return $text === '' ? null : mb_substr($text, 0, $max);
    }
}
