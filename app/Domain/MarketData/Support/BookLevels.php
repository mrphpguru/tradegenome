<?php

namespace App\Domain\MarketData\Support;

/**
 * Best bid / best ask out of a best-5 book.
 *
 * A plain function, shared rather than duplicated, because the padding rule below is subtle and
 * must be identical everywhere it is applied: option strikes and futures quotes now both derive
 * executable prices, and a divergence between the two would show up as a zero ask in one store and
 * a null in the other, for the same instrument, in the same minute.
 */
final class BookLevels
{
    /**
     * The best price on one side, with the size resting there.
     *
     * Chosen by price rather than by position — "level 0 is best" is a provider convention we would
     * be assuming, not something the payload guarantees.
     *
     * The trap is padding: feeds fill both sides to a fixed five levels with price=0 rows, and
     * taking the minimum sell price straight off that padding reports an ask of ZERO — an
     * instrument that looks free, on exactly the illiquid strikes a condor is built from.
     * Non-positive prices are dropped before choosing; a side with nothing real left returns nulls.
     *
     * @param  list<array{price?: float|int|string, quantity?: int|string}>|null  $levels
     * @return array{0: ?float, 1: ?int} [price, quantity]
     */
    public static function best(?array $levels, bool $highest): array
    {
        if (! is_array($levels) || $levels === []) {
            return [null, null];
        }

        $real = array_values(array_filter(
            $levels,
            fn ($l) => is_array($l) && (float) ($l['price'] ?? 0) > 0,
        ));

        if ($real === []) {
            return [null, null];
        }

        $chosen = $real[0];
        foreach ($real as $level) {
            $better = $highest
                ? (float) $level['price'] > (float) $chosen['price']
                : (float) $level['price'] < (float) $chosen['price'];

            if ($better) {
                $chosen = $level;
            }
        }

        // A real price with an absent size is still a usable price; only the size is unknown.
        $quantity = isset($chosen['quantity']) && (int) $chosen['quantity'] >= 0
            ? (int) $chosen['quantity']
            : null;

        return [(float) $chosen['price'], $quantity];
    }

    /**
     * Both sides at once, in the order every caller wants them.
     *
     * @param  array{buy?: list<array<string, mixed>>, sell?: list<array<string, mixed>>}|null  $depth
     * @return array{bid: ?float, bid_qty: ?int, ask: ?float, ask_qty: ?int}
     */
    public static function topOfBook(?array $depth): array
    {
        [$bid, $bidQty] = self::best($depth['buy'] ?? null, highest: true);
        [$ask, $askQty] = self::best($depth['sell'] ?? null, highest: false);

        return ['bid' => $bid, 'bid_qty' => $bidQty, 'ask' => $ask, 'ask_qty' => $askQty];
    }
}
