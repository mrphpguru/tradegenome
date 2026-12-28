<?php

namespace App\Domain\StrategyCompiler\Blocks;

use App\Domain\MarketData\Sessions\SessionCatalog;

/**
 * THE market packs library for Laravel (config/market_packs.json; SC-1 R19, owner 20 Dec 2026: one builder, a
 * different view per market). The builder's first screen reads it: the pack cards, each pack's assets, what can be
 * traded on an asset and the timeframes. Nothing here runs a rule; markets stay the rule vocabulary's ids.
 */
class MarketPacks
{
    private static ?array $file = null;

    public static function all(): array
    {
        return self::$file ??= json_decode((string) file_get_contents(base_path('config/market_packs.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return list<array<string, mixed>> */
    public static function packs(): array
    {
        return self::all()['packs'];
    }

    public static function pack(?string $id): ?array
    {
        foreach (self::packs() as $p) {
            if ($p['id'] === $id) {
                return $p;
            }
        }

        return null;
    }

    public static function asset(?string $pack, ?string $id): ?array
    {
        foreach (self::pack($pack)['assets'] ?? [] as $a) {
            if ($a['id'] === $id) {
                return $a;
            }
        }

        return null;
    }

    /** The pack and asset a rule's market belongs to (a saved rule opens on its own pack). */
    public static function ofMarket(?string $market): ?array
    {
        foreach (self::packs() as $p) {
            foreach ($p['assets'] as $a) {
                if ($market !== null && $a['market'] === $market) {
                    return ['pack' => $p, 'asset' => $a];
                }
            }
        }

        return null;
    }

    public static function firstBuilt(array $pack): ?array
    {
        foreach ($pack['assets'] as $a) {
            if ($a['status'] === 'built') {
                return $a;
            }
        }

        return null;
    }

    /** @return array<string, array<string, mixed>> */
    public static function trades(): array
    {
        return self::all()['trades'];
    }

    /** @return list<string> */
    public static function timeframes(): array
    {
        return self::all()['timeframes'];
    }

    public static function defaultTf(): string
    {
        return self::all()['default_tf'];
    }

    /**
     * The builder's first screen from a video (owner 28 Dec 2026: "program must fill the builder first screen"): the
     * instrument the AI read ({symbol, kind, exchange, tf, at}) placed on our packs by their assets' `aliases`. The pack
     * the video names (MCX / NSE) wins; else the dollar markets (Crypto pack: XAUUSD is spot gold in dollars around the
     * clock, as the CoinDCX perpetual), then NSE, then MCX. A timeframe we do not offer becomes the nearest one we do.
     *
     * @return array{pack: string, asset: string, market: string, trade: string, tf: string, said: list<string>}|null
     */
    public static function fromVideo(?array $inst): ?array
    {
        $sym = strtoupper(preg_replace('/\s+/', '', (string) ($inst['symbol'] ?? '')));
        if ($sym === '') {
            return null;
        }
        $ex = strtolower((string) ($inst['exchange'] ?? ''));
        $rank = fn (array $p) => [$p['id'] === $ex ? 0 : 1, array_search($p['id'], ['crypto', 'nse', 'mcx'], true) === false ? 9 : array_search($p['id'], ['crypto', 'nse', 'mcx'], true)];
        $packs = self::packs();
        usort($packs, fn ($a, $b) => $rank($a) <=> $rank($b));
        foreach ($packs as $p) {
            foreach ($p['assets'] as $a) {
                $names = array_map(fn ($x) => strtoupper(preg_replace('/\s+/', '', (string) $x)), $a['aliases'] ?? []);
                if (($a['status'] ?? '') !== 'built' || ($a['market'] ?? null) === null || (! in_array($sym, $names, true) && $sym !== strtoupper((string) $a['market']))) {
                    continue;
                }
                $kind = (string) ($inst['kind'] ?? '');
                $trade = in_array($kind, $a['trades'], true) ? $kind : (in_array('futures', $a['trades'], true) && $kind !== 'options' ? 'futures' : $a['trades'][0]);
                [$tf, $near] = self::nearestTf((string) ($inst['tf'] ?? ''));
                $at = isset($inst['at']) && $inst['at'] ? ' ('.$inst['at'].')' : '';
                $said = ['From the video: '.trim(($inst['symbol'] ?? '').' '.(! empty($inst['exchange']) ? 'on '.$inst['exchange'] : '')).' on the '.(($inst['tf'] ?? '') ?: '?').' chart'.$at
                    .($p['id'] === 'crypto' && $ex !== 'crypto' && ! in_array($ex, ['binance', 'coindcx', 'bybit'], true) ? ' → '.$a['name'].', the same dollar price around the clock' : '')];
                if ($near) {
                    $said[] = 'The video uses '.strtoupper((string) $inst['tf']).' candles; the nearest the builder offers is '.strtoupper($tf).'.';
                }

                return ['pack' => $p['id'], 'asset' => $a['id'], 'market' => $a['market'], 'trade' => $trade, 'tf' => $tf, 'said' => $said];
            }
        }

        return null;
    }

    /** @return array{0: string, 1: bool} the builder's timeframe nearest to $tf, and whether it differs */
    private static function nearestTf(string $tf): array
    {
        $min = fn (string $t) => preg_match('/^(\d+)([mhd])$/', strtolower($t), $m) ? (int) $m[1] * ['m' => 1, 'h' => 60, 'd' => 1440][$m[2]] : null;
        $want = $min($tf);
        if ($want === null) {
            return [self::defaultTf(), false];
        }
        $best = self::defaultTf();
        foreach (self::timeframes() as $t) {
            if (abs(log(max(1, $min($t))) - log(max(1, $want))) < abs(log(max(1, $min($best))) - log(max(1, $want)))) {
                $best = $t;
            }
        }

        return [$best, $best !== strtolower($tf)];
    }

    /** A pack's hours in words, from THE session catalog (SC-1 R17): never a clock time written here. */
    public static function hoursWords(array $pack): string
    {
        if (isset($pack['hours_words'])) {
            return $pack['hours_words'];
        }
        $h = SessionCatalog::marketHours($pack['session_venue']);
        if (strtolower($pack['session_venue']) === 'mcx') {  // the close moves with New York's clock: say today's and why
            $today = SessionCatalog::mcxClose(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));

            return $h['open'].' to '.$today.' IST (23:30 while New York is on summer time, 23:55 otherwise), Monday to Friday';
        }

        $ist = $h['tz'] === 'Asia/Kolkata' ? ' IST' : SessionCatalog::inIst($h['open'], $h['close'], $h['tz']);

        return $h['open'].' to '.$h['close'].$ist.', Monday to Friday';
    }
}
