<?php

namespace App\Domain\StrategyCompiler\Blocks;

use App\Domain\MarketData\Sessions\SessionCatalog;

/**
 * The global level registry (config/levels.json, SB-4 P1): named levels a rule points at as lvl:<kind>[:<session>].<output>
 * — the previous trading day, the previous week, the previous instance of any named session of the session catalog.
 * Laravel lists, checks and words them; Sentinel (strategies/levels.py) computes their prices.
 */
class LevelRegistry
{
    private static ?array $registry = null;

    public static function registry(): array
    {
        return self::$registry ??= json_decode((string) file_get_contents(base_path('config/levels.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return array{0: string, 1: ?string, 2: ?string}|null kind, session, output — null when not a valid level ref */
    public static function parse(string $ref): ?array
    {
        if (! str_starts_with($ref, 'lvl:')) {
            return null;
        }
        [$base, $out] = array_pad(explode('.', substr($ref, 4), 2), 2, null);
        $parts = explode(':', $base);
        $kind = $parts[0];
        $k = self::registry()['kinds'][$kind] ?? null;
        $session = $parts[1] ?? null;
        if ($k === null || (($k['session'] ?? false) && ! $session) || (! ($k['session'] ?? false) && $session)) {
            return null;
        }
        if ($session !== null && SessionCatalog::namedWindow($session) === null) {
            return null;
        }
        if ($out !== null && ! isset(self::registry()['outputs'][$out])) {
            return null;
        }

        return [$kind, $session, $out];
    }

    /** A level ref usable for this market, giving what the setting needs (high and low / an output). */
    public static function valid(string $ref, ?string $market, array $needs): bool
    {
        $p = self::parse($ref);
        if ($p === null) {
            return false;
        }
        if ($p[1] !== null && ! in_array(SessionCatalog::setOf($market), SessionCatalog::namedWindow($p[1])['sets'], true)) {
            return false;
        }
        if ($p[2] !== null) {
            return true;
        }

        return $needs !== [] && array_diff($needs, ['high', 'low', 'range']) === [];
    }

    public static function words(string $ref): string
    {
        $p = self::parse($ref);
        if ($p === null) {
            return $ref;
        }
        [$kind, $session, $out] = $p;
        $name = self::registry()['kinds'][$kind]['name'];
        if ($session !== null) {
            $name = str_replace('{session}', SessionCatalog::namedWindow($session)['name'], $name);
        }

        return 'the '.$name.($out !== null ? "'s ".self::registry()['outputs'][$out] : '');
    }

    /**
     * Builder dropdown options for a market: value => label ("Level · previous New York cash session · high").
     *
     * @return array<string, string>
     */
    public static function options(?string $market, bool $whole, array $needs = []): array
    {
        $bases = ['lvl:prev_day' => 'previous trading day', 'lvl:prev_week' => 'previous week'];
        foreach (SessionCatalog::namedWindows($market) as $w) {
            $bases['lvl:prev:'.$w['id']] = 'previous '.$w['name'];
        }
        $out = [];
        foreach ($bases as $v => $name) {
            if ($whole && $needs !== [] && array_diff($needs, ['high', 'low', 'range']) === []) {
                $out[$v] = 'Level · '.$name.' (high and low)';
            }
            foreach (['high', 'low', 'mid'] as $o) {
                $out["{$v}.{$o}"] = 'Level · '.$name.' · '.self::registry()['outputs'][$o];
            }
        }

        return $out;
    }
}
