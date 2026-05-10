<?php

namespace App\Domain\Trades\Support;

use App\Domain\Trades\Enums\TradeSide;

/**
 * Decimal-safe P&L and R-multiple math.
 *
 * All inputs are decimal-as-string (matching Eloquent's decimal:8 cast contract).
 * Outputs are also strings; never cast to float in the call chain.
 */
final class PnlCalculator
{
    private const SCALE = 8;

    /**
     * Realized P&L in instrument units.
     *   Long  (buy):  (exit - entry) * quantity
     *   Short (sell): (entry - exit) * quantity
     */
    public static function calculate(
        TradeSide $side,
        string $quantity,
        string $entryPrice,
        string $exitPrice,
    ): string {
        $diff = $side === TradeSide::Buy
            ? bcsub($exitPrice, $entryPrice, self::SCALE)
            : bcsub($entryPrice, $exitPrice, self::SCALE);

        return bcmul($diff, $quantity, self::SCALE);
    }

    /**
     * R-multiple = realized move / planned risk.
     * Returns null when stop_loss was not set or risk is zero.
     */
    public static function rMultiple(
        TradeSide $side,
        string $entryPrice,
        string $exitPrice,
        ?string $stopLoss,
    ): ?string {
        if ($stopLoss === null || $stopLoss === '') {
            return null;
        }

        if ($side === TradeSide::Buy) {
            $reward = bcsub($exitPrice, $entryPrice, self::SCALE);
            $risk   = bcsub($entryPrice, $stopLoss, self::SCALE);
        } else {
            $reward = bcsub($entryPrice, $exitPrice, self::SCALE);
            $risk   = bcsub($stopLoss, $entryPrice, self::SCALE);
        }

        if (bccomp($risk, '0', self::SCALE) <= 0) {
            return null;
        }

        return bcdiv($reward, $risk, 2);
    }

    public static function isWin(string $pnl): bool
    {
        return bccomp($pnl, '0', self::SCALE) > 0;
    }

    public static function isLoss(string $pnl): bool
    {
        return bccomp($pnl, '0', self::SCALE) < 0;
    }
}
