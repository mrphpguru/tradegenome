<?php

namespace App\Domain\Strategy\Support;

/**
 * A rule version's paper record as Sentinel's runner writes it (mockup 115, phase 2; contract SB-3 §4d):
 * storage/bot-sentinel/strategy-paper/v<version id>__<market>.json = {summary {trades, win_pct, net_r, avg_r}, since,
 * updated_at, trades [...]}. Read only; Laravel never computes paper results.
 */
final class PaperRecord
{
    public static function dir(): string
    {
        return storage_path('bot-sentinel/strategy-paper');
    }

    /** @return array<string, mixed>|null */
    public static function read(int $versionId, string $market): ?array
    {
        $path = self::dir().'/v'.$versionId.'__'.$market.'.json';
        if (! preg_match('/^[a-z]{1,16}$/', $market) || ! is_file($path)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($path), true);

        return is_array($data) ? $data : null;
    }
}
