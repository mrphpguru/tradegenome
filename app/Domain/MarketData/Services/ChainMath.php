<?php

namespace App\Domain\MarketData\Services;

/**
 * Pure option-chain math shared by the live view and the historical series — PCR
 * ratio, max pain, and the ATM±span strike window. Operates on plain rows
 * (['strike'=>float,'ce'=>int,'pe'=>int]) so it's decoupled from models/DTOs.
 */
final class ChainMath
{
    public static function pcr(int|float $totalPe, int|float $totalCe): ?float
    {
        return $totalCe > 0 ? round($totalPe / $totalCe, 2) : null;
    }

    /**
     * Strike at which total option-buyer payout is smallest (writers lose least):
     * for each K, Σ CE_OI(s<K)·(K−s) + Σ PE_OI(s>K)·(s−K).
     *
     * @param  array<int, array{strike: float, ce: int, pe: int}>  $rows
     */
    public static function maxPain(array $rows): ?float
    {
        if ($rows === []) {
            return null;
        }

        $best = null;
        $bestPain = INF;
        foreach ($rows as $k) {
            $pain = 0.0;
            foreach ($rows as $s) {
                if ($s['strike'] < $k['strike']) {
                    $pain += $s['ce'] * ($k['strike'] - $s['strike']);
                } elseif ($s['strike'] > $k['strike']) {
                    $pain += $s['pe'] * ($s['strike'] - $k['strike']);
                }
            }
            if ($pain < $bestPain) {
                $bestPain = $pain;
                $best = $k['strike'];
            }
        }

        return $best;
    }

    /**
     * The 2·span+1 rows centred on the ATM strike.
     *
     * @param  array<int, array{strike: float, ce: int, pe: int}>  $rows
     * @return array<int, array{strike: float, ce: int, pe: int}>
     */
    public static function band(array $rows, float $atm, int $span): array
    {
        usort($rows, fn ($a, $b) => $a['strike'] <=> $b['strike']);

        $idx = null;
        foreach ($rows as $i => $r) {
            if ($r['strike'] === $atm) {
                $idx = $i;
                break;
            }
        }

        return $idx === null ? [] : array_slice($rows, max(0, $idx - $span), 2 * $span + 1);
    }
}
