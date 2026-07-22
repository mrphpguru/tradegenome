<?php

namespace App\Domain\Analyst\Evidence\Support;

use App\Domain\Analyst\Evidence\ValueObjects\EvidenceContext;

/**
 * Pure chain arithmetic shared by more than one builder. Lives here so builders stay independent of
 * each other — Structure and Defenders both need "the walls between spot and the strike" without
 * either knowing the other exists.
 */
final class ChainReader
{
    /** How many strikes on a side count as walls. Mirrors the top-5 convention already used by the migration heatmap. */
    public const WALL_RANK = 5;

    /**
     * Strikes standing between spot and the candidate that carry top-rank OI on the relevant side,
     * nearest to spot first.
     *
     * @return list<array{strike: float, oi: int, isHeaviest: bool}>
     */
    public static function wallsBetween(EvidenceContext $context): array
    {
        $window = $context->window;
        $spot = $window->spot();
        if ($spot === null || ! $window->hasChain()) {
            return [];
        }

        $isCall = $context->subject->isCall();
        $target = $context->subject->strike;
        $field = $isCall ? 'ce_oi' : 'pe_oi';

        $ranked = self::topStrikes($window->strikesNow, $field, self::WALL_RANK);
        if ($ranked === []) {
            return [];
        }

        $heaviest = $ranked[0]['strike'];

        $between = array_values(array_filter($ranked, function (array $row) use ($isCall, $spot, $target) {
            // Strictly between: the candidate strike itself is what he is selling, not an obstacle
            // in front of it. Matches the card's "2 call walls between spot and strike" example.
            return $isCall
                ? ($row['strike'] > $spot && $row['strike'] < $target)
                : ($row['strike'] < $spot && $row['strike'] > $target);
        }));

        usort($between, fn ($a, $b) => $isCall
            ? $a['strike'] <=> $b['strike']
            : $b['strike'] <=> $a['strike']);

        return array_map(fn (array $row) => [
            'strike' => $row['strike'],
            'oi' => $row['oi'],
            'isHeaviest' => $row['strike'] === $heaviest,
        ], $between);
    }

    /**
     * @param  array<string, array<string, mixed>>  $strikes
     * @return list<array{strike: float, oi: int}>
     */
    public static function topStrikes(array $strikes, string $field, int $limit): array
    {
        $rows = [];
        foreach ($strikes as $key => $data) {
            $oi = (int) ($data[$field] ?? 0);
            if ($oi > 0) {
                $rows[] = ['strike' => (float) $key, 'oi' => $oi];
            }
        }

        usort($rows, fn ($a, $b) => $b['oi'] <=> $a['oi']);

        return array_slice($rows, 0, $limit);
    }
}
