<?php

namespace App\Domain\Strategy\Support;

/**
 * What every screen says about one option leg (owner 28 Dec 2026: "Call sold 380 at … if any closed entry exit total
 * lose, how far from strike started, now how far"): side, strike, entry, exit or price now, money, and how far the price
 * is from the strike. Reads the legs as Sentinel's options/position.py leaves them; the Story says the same in
 * resources/js/story-player.js.
 */
final class LegWords
{
    /** @return list<array{name: string, prices: string, gain: ?float, strike: ?string}> */
    public static function of(array $legs, bool $open = false): array
    {
        return array_map(function (array $lg) use ($open): array {
            $over = ! $open || ($lg['stopped'] ?? null) !== null;
            $out = $lg['exit'] ?? null;
            [$from, $to] = [self::away($lg, 'atm_ref'), self::away($lg, 'atm_now')];

            return [
                'name' => ($lg['side'] === 'sell' ? 'Sold ' : 'Bought ').($lg['kind'] === 'FUT' ? 'future' : self::num($lg['strike'] ?? 0).($lg['kind'] === 'CE' ? ' call' : ' put'))
                    .(empty($lg['again']) ? '' : ', entered again'),
                'prices' => 'entry '.self::num($lg['entry']).($out === null ? '' : ($over ? ', exit ' : ', now ').self::num($out)),
                'gain' => $out === null || ! isset($lg['qty']) ? null : round(($lg['entry'] - $out) * $lg['qty'] * ($lg['side'] === 'sell' ? 1 : -1)),
                'strike' => $from === null ? null : 'From strike: price '.$from.($to === null ? '' : ($over ? '. At close ' : '. Now ').$to),
            ];
        }, array_values($legs));
    }

    public static function num(mixed $v): string
    {
        $s = number_format((float) $v, 2);

        return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s;
    }

    /** "303.5, 26.5 away": the price a leg's strike is measured against, and how far the strike is from it. */
    private static function away(array $lg, string $k): ?string
    {
        if (($lg['strike'] ?? null) === null || ($lg[$k] ?? null) === null) {
            return null;
        }
        $d = ($lg['strike'] - $lg[$k]) * ($lg['kind'] === 'CE' ? 1 : -1);

        return self::num($lg[$k]).', '.(abs($d) < 0.005 ? '0 away' : self::num(abs($d)).($d > 0 ? ' away' : ' past'));
    }
}
