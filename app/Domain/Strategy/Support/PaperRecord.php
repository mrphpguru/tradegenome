<?php

namespace App\Domain\Strategy\Support;

use Carbon\CarbonImmutable;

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

    /** The same trades checked every second on live prices (alerts/legwatch.py), beside the record that counts. */
    public static function secondsDir(): string
    {
        return storage_path('bot-sentinel/strategy-paper-seconds');
    }

    /** @return array<string, mixed>|null */
    public static function read(int $versionId, string $market): ?array
    {
        return self::file(self::dir(), $versionId, $market);
    }

    /** @return ?array{trades: int, minute: float, second: float, rows: list<array{day: string, minute: float, second: float}>, open: ?array{live: bool, net: ?float}} both ways of checking, newest trade first */
    public static function seconds(int $versionId, string $market): ?array
    {
        $r = self::file(self::secondsDir(), $versionId, $market);
        if ($r === null) {
            return null;
        }
        $all = collect($r['trades'] ?? [])->sortByDesc('at_ms');
        $done = $all->filter(fn ($t) => $t['state'] === 'final' && $t['seconds'] > 0 && in_array($t['minute']['status'] ?? null, ['win', 'loss'], true));
        $open = $all->first(fn ($t) => in_array($t['state'], ['open', 'closed'], true) && $t['checked_ms'] > now()->subMinutes(2)->getTimestampMs());

        return $done->isEmpty() && ! $open ? null : ['trades' => $done->count(), 'minute' => (float) $done->sum('minute.net_inr'), 'second' => (float) $done->sum('net_inr'),
            'rows' => $done->map(fn ($t) => ['day' => CarbonImmutable::createFromTimestampMs((int) $t['at_ms'])->timezone('Asia/Kolkata')->format('j M'), 'minute' => (float) $t['minute']['net_inr'], 'second' => (float) $t['net_inr']])->values()->all(),
            'open' => $open ? ['live' => $open['seconds'] > 0, 'net' => $open['net_inr'] ?? null] : null];
    }

    /** The trade that is open now, however long ago it started (alerts/irpaper.py open_row). @return ?array{since: CarbonImmutable, day: int, looked: CarbonImmutable, net: ?float, conf_ms: ?int, words: list<string>, legs: list<array>} */
    public static function open(?array $record): ?array
    {
        $o = collect($record['open'] ?? [])->sortBy('entry_ms')->last();
        if (! $o) {
            return null;
        }
        $at = fn (string $k) => CarbonImmutable::createFromTimestampMs((int) $o[$k])->timezone('Asia/Kolkata');
        $words = isset($o['legs']) ? [] : array_values(array_filter([($o['side'] === 'long' ? 'Bought at ' : 'Sold at ').(float) $o['entry'], ($o['stop_now'] ?? null) !== null ? 'stop '.(float) $o['stop_now'] : null, ($o['target'] ?? null) !== null ? 'target '.(float) $o['target'] : null]));

        return ['since' => $at('entry_ms'), 'day' => (int) $at('entry_ms')->startOfDay()->diffInDays($at('at_ms')->startOfDay()) + 1, 'looked' => $at('at_ms'), 'net' => $o['net_inr'] ?? null, 'conf_ms' => $o['conf_ms'] ?? null, 'words' => $words, 'legs' => LegWords::of($o['legs'] ?? [], open: true)];
    }

    private static function file(string $dir, int $versionId, string $market): ?array
    {
        $path = $dir.'/v'.$versionId.'__'.$market.'.json';
        if (! preg_match('/^[a-z][a-z_]{0,15}$/', $market) || ! is_file($path)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($path), true);

        return is_array($data) ? $data : null;
    }
}
