<?php

namespace App\Domain\StrategyCompiler\Blocks;

/**
 * THE crypto perpetual library for Laravel (config/perp_rules.json; SC-1 R19, owner 23 Dec 2026: "use library, config, no
 * hard coding"). Wallets, size modes, the test wallet, leverage choices, the liquidation estimate and fees. The builder's
 * How much step, the rule check (ir.money) and the backtest money numbers read it; Sentinel's perp_rules.py reads the
 * same file.
 */
final class PerpRules
{
    private static ?array $file = null;

    public static function all(): array
    {
        return self::$file ??= json_decode((string) file_get_contents(base_path('config/perp_rules.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public static function wallet(?string $id): ?array
    {
        return self::all()['wallets'][$id ?? ''] ?? null;
    }

    /** A new crypto rule's money: the default wallet, a fixed amount at risk, the default leverage and test wallet. */
    public static function defaults(?string $wallet = null): array
    {
        $c = self::all();
        $w = self::wallet($wallet) !== null ? $wallet : $c['default_wallet'];

        return ['wallet' => $w, 'size' => ['mode' => $c['default_size_mode'], 'value' => self::sizeDefault($c['default_size_mode'], $w)],
            'leverage' => $c['leverage']['default'], 'test_wallet' => $c['wallets'][$w]['test_wallet_default']];
    }

    public static function sizeDefault(string $mode, string $wallet): float|int
    {
        $c = self::all();

        return $mode === 'fixed' ? $c['wallets'][$wallet]['size_default'] : $c['size_modes'][$mode]['default'];
    }

    /** How far from entry the position is liquidated, as a share of the price (null at no leverage limit). */
    public static function liquidationDistance(float $leverage): float
    {
        return (float) self::all()['liquidation_share'] / max(1.0, $leverage);
    }

    /** The wallet money a position of this value locks (Sentinel perp_rules.margin_of is the same). */
    public static function marginOf(float $value, float $leverage): float
    {
        return $value / max(1.0, $leverage);
    }

    /** CoinDCX fee per fill for a market, as a share of the trade value. */
    public static function feePerFill(?string $market): float
    {
        $f = self::all()['fees'];

        return (float) ($f['per_fill'][$market ?? ''] ?? $f['per_fill_other']);
    }

    /** From this share (%) of the money at risk, the backtest says that costs are large. */
    public static function costWarnPct(): float
    {
        return (float) self::all()['cost_warn_pct'];
    }

    /** The money a trade risks, in the wallet's currency, before compounding (a % is of the test wallet). */
    public static function riskOf(array $money): float
    {
        $v = (float) ($money['size']['value'] ?? 0);

        return ($money['size']['mode'] ?? 'fixed') === 'pct' ? (float) ($money['test_wallet'] ?? 0) * $v / 100 : $v;
    }

    /** Plain-words errors for ir.money (empty = fine). */
    public static function errors(mixed $money): array
    {
        if (! is_array($money)) {
            return ['must be an object'];
        }
        $c = self::all();
        $out = [];
        foreach (array_diff(array_keys($money), ['wallet', 'size', 'leverage', 'test_wallet']) as $k) {
            $out[] = "{$k} is not part of money";
        }
        if (! isset($c['wallets'][$money['wallet'] ?? ''])) {
            $out[] = 'wallet must be one of '.implode(', ', array_keys($c['wallets']));
        }
        $mode = $money['size']['mode'] ?? null;
        $v = $money['size']['value'] ?? null;
        if (! isset($c['size_modes'][$mode ?? ''])) {
            $out[] = 'size.mode must be one of '.implode(', ', array_keys($c['size_modes']));
        } elseif (! is_numeric($v) || $v < $c['size_modes'][$mode]['min'] || $v > $c['size_modes'][$mode]['max']) {
            $out[] = 'size.value must be between '.$c['size_modes'][$mode]['min'].' and '.$c['size_modes'][$mode]['max'];
        }
        if (! in_array($money['leverage'] ?? null, $c['leverage']['choices'], true)) {
            $out[] = 'leverage must be one of '.implode(', ', $c['leverage']['choices']);
        }
        $tw = $money['test_wallet'] ?? null;
        if (! is_numeric($tw) || $tw < $c['test_wallet']['min'] || $tw > $c['test_wallet']['max']) {
            $out[] = 'test_wallet must be between '.$c['test_wallet']['min'].' and '.$c['test_wallet']['max'];
        }

        return $out;
    }
}
