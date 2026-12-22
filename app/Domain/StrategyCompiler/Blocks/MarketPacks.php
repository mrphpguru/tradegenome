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
