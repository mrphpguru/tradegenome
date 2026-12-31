<?php

namespace App\Domain\StrategyCompiler\Blocks;

use App\Domain\MarketData\Sessions\SessionCatalog;

/**
 * THE Mark Library catalog for Laravel (config/marks.json, SB-4 §7d, THUMB RULE SC-1 R18, owner 19 Dec 2026): which
 * marks a rule may name, their names and plain words, and the builder's tick lists. Laravel never calculates a mark:
 * Sentinel's bots/tradegenome_sentinel/marks/ does (one calculator per mark). Sessions and earlier levels keep their
 * own readers (SessionCatalog, LevelRegistry); a rule names every mark the same way: session:<id>,
 * lvl:<kind>[:<session>], open:<period>, round:<step>. Python's marks.valid / marks.name give the same answers.
 */
class MarkCatalog
{
    private static ?array $catalog = null;

    public static function catalog(): array
    {
        return self::$catalog ??= json_decode((string) file_get_contents(base_path('config/marks.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public static function entry(string $id): ?array
    {
        foreach (self::catalog()['marks'] as $m) {
            if ($m['id'] === $id) {
                return $m;
            }
        }

        return null;
    }

    /** @return array{0: string, 1: string}|null [id, parameter] of a built mark item */
    public static function parse(mixed $item): ?array
    {
        if (! is_string($item) || ! str_contains($item, ':')) {
            return null;
        }
        [$id, $arg] = explode(':', $item, 2);
        $e = self::entry($id);

        return $e !== null && ($e['status'] ?? '') === 'built' ? [$id, $arg] : null;
    }

    /** Markets with a Sentinel profile (instrument/profile.py PROFILES): Sentinel's liquidity levels exist there (liq-1, 29 Dec 2026). */
    public const LIQ_MARKETS = ['xau', 'ng', 'natgas', 'xag', 'cl', 'btc', 'eth', 'nifty'];

    /**
     * The room check's tick lists (room-1, 29 Dec 2026), group => [item => label]: Sentinel's liquidity levels first where the
     * market has them (liq-1), then the same lists as "Mark levels".
     *
     * @return array<string, array<string, string>>
     */
    public static function roomOptions(?string $market): array
    {
        $liq = [];
        if ($market === null || in_array($market, self::LIQ_MARKETS, true)) {
            foreach (self::entry('liq')['param']['values'] as $v) {
                $liq['liq:'.$v] = ucfirst(self::entry('liq')['param']['words'][$v]);
            }
        }

        return ($liq === [] ? [] : ["Sentinel's liquidity levels" => $liq]) + self::options($market);
    }

    /** An item a "Mark levels" step may tick for this market. */
    public static function valid(mixed $item, ?string $market): bool
    {
        $p = self::parse($item);
        if ($p === null) {
            return false;
        }
        [$id, $arg] = $p;

        return match ($id) {
            'session' => ($w = SessionCatalog::namedWindow($arg)) !== null && in_array(SessionCatalog::setOf($market), $w['sets'], true),
            'lvl' => ($l = LevelRegistry::parse((string) $item)) !== null && $l[2] === null && LevelRegistry::valid((string) $item, $market, ['high', 'low']),
            'open', 'gap' => in_array($arg, self::entry($id)['param']['values'], true),
            'liq' => in_array($arg, self::entry($id)['param']['values'], true) && ($market === null || in_array($market, self::LIQ_MARKETS, true)),
            'poi' => in_array($arg, self::entry($id)['param']['values'], true),
            'round' => is_numeric($arg) && (float) $arg > 0,
            'range' => (bool) preg_match('/^([01]\d|2[0-3]):[0-5]\d-([01]\d|2[0-3]):[0-5]\d$/', $arg),
            default => false,
        };
    }

    /** "Pre-Tokyo range (Globex range)", "previous trading day", "today's open", "round numbers (every 50)". */
    public static function name(string $item): string
    {
        $p = self::parse($item);
        if ($p === null) {
            return $item;
        }
        [$id, $arg] = $p;

        return match ($id) {
            'session' => SessionCatalog::namedWindow($arg)['name'] ?? $arg,
            'lvl' => preg_replace('/^the /', '', LevelRegistry::words($item)),
            'open', 'gap', 'liq', 'poi' => self::entry($id)['param']['words'][$arg] ?? $item,
            'round' => 'round numbers (every '.self::num($arg).')',
            'range' => 'the '.str_replace('-', '–', $arg).' range',
            default => $item,
        };
    }

    /** Plain words in a rule sheet: a session with today's times in the rule's zone and IST. */
    public static function words(string $item, string $tz): string
    {
        if (str_starts_with($item, 'session:') && SessionCatalog::namedWindow(substr($item, 8)) !== null) {
            return "today's ".SessionCatalog::words(['session' => substr($item, 8)], $tz);
        }
        $n = self::name($item);

        return str_starts_with($item, 'lvl:') ? 'the '.$n : $n;
    }

    /**
     * The builder's tick lists for a market, group => [item => label]: today's sessions, earlier levels, open lines,
     * round numbers (steps suggested per market by the catalog).
     *
     * @return array<string, array<string, string>>
     */
    public static function options(?string $market): array
    {
        $today = $earlier = $open = $round = [];
        foreach (SessionCatalog::namedWindows($market) as $w) {
            $today['session:'.$w['id']] = $w['name'];
        }
        $earlier['lvl:prev_day'] = 'previous trading day';
        $earlier['lvl:prev_week'] = 'previous week';
        foreach (SessionCatalog::namedWindows($market) as $w) {
            $earlier['lvl:prev:'.$w['id']] = 'previous '.$w['name'];
        }
        foreach (self::entry('open')['param']['values'] as $v) {
            $open['open:'.$v] = self::entry('open')['param']['words'][$v];
        }
        foreach (self::entry('gap')['param']['values'] as $v) {  // gap-1 (28 Dec 2026): NDOG / NWOG, the overnight gap
            $open['gap:'.$v] = self::entry('gap')['param']['words'][$v];
        }
        $suggest = self::entry('round')['param']['suggest'];
        foreach ($suggest[strtolower((string) $market)] ?? $suggest['default'] as $s) {
            $round['round:'.self::num((string) $s)] = 'every '.self::num((string) $s);
        }

        return ["Today's sessions (ready once the session has ended)" => $today, 'Earlier levels' => $earlier,
            'Open lines and opening gaps' => $open, 'Round numbers' => $round];
    }

    /**
     * The same marks as a "Level" start's tap list (owner 24 Dec 2026, mockup trend-lines/levels): three plain groups, the
     * usual ones in front (config/marks.json › level_events.picker) and the rest behind "+ More".
     *
     * @return list<array{title: string, main: array<string, string>, more: array<string, string>}>
     */
    public static function levelGroups(?string $market, bool $zones = false): array
    {
        [$today, $earlier, $open, $round] = array_values(self::options($market));
        $picker = self::entry('level_events')['picker'];
        $usual = $picker['main'];
        $today = array_diff_key($today, array_flip($picker['hide']));  // a whole day ends with the day
        $keys = array_keys($round);
        $usual[] = $keys[max(0, count($keys) - 2)] ?? '';
        $out = [];
        foreach (['Earlier high and low' => $earlier, "Today's session high and low, once it has ended" => $today,
            'One price' => $open + array_map(fn ($l) => 'round numbers, '.$l, $round)] as $title => $items) {
            $items = array_map(fn ($l) => ucfirst($l === 'previous trading day' ? 'previous day' : $l), $items);
            $main = array_intersect_key($items, array_flip($usual));
            $out[] = ['title' => $title, 'main' => count($main) > 1 ? $main : $items, 'more' => count($main) > 1 ? array_diff_key($items, $main) : []];
        }
        if ($zones) {  // poi-1 (owner 31 Dec 2026, "POI … OB FVG"): the level start only; a zone counts until price first comes back to it
            $poi = self::entry('poi')['param'];
            $main = [];
            foreach ($poi['values'] as $v) {
                $main['poi:'.$v] = ucfirst($poi['words'][$v]);
            }
            $out[] = ['title' => 'Untouched zones (POI), made before the start window', 'main' => $main, 'more' => []];
        }

        return $out;
    }

    /** "the previous trading day's high and low", "today's London high and low", "today's open", "round numbers (every 50)". */
    public static function levelWords(string $item): string
    {
        $n = self::name($item);

        return match (true) {
            str_starts_with($item, 'lvl:') => "the {$n}'s high and low",
            str_starts_with($item, 'session:') => "today's {$n} high and low",
            default => $n,
        };
    }

    /** The same mark on another market: a round-number step becomes that market's own step of the same rank. */
    public static function onMarket(string $item, ?string $from, ?string $to): string
    {
        if (! str_starts_with($item, 'round:')) {
            return $item;
        }
        [$mine, $theirs] = array_map(fn ($m) => array_keys(array_values(self::options($m))[3]), [$from, $to]);

        return $theirs[min((int) array_search($item, $mine, true), count($theirs) - 1)];
    }

    private static function num(string $v): string
    {
        return rtrim(rtrim(number_format((float) $v, 4, '.', ''), '0'), '.');
    }
}
