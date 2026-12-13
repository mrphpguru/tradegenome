<?php

namespace App\Domain\PublicLab\Support;

/**
 * One past trade replayed with the visitor's own stop (doc 111 §10.12): the stop at m × the rule's stop distance, the
 * rule's own exit otherwise. In R of the rule's risk. When a wider stop outlives the rule's stop, the trade runs on the
 * published bars to the rule's target or the last bar. Reads only the replay's bars; nothing is recomputed elsewhere.
 */
final class OwnStopOutcome
{
    public const MULTS = [0.5, 1.0, 1.5, 2.0];

    /**
     * @param  list<array{0: int, 1: string, 2: string, 3: string, 4: string}>  $bars  1M [ms, o, h, l, c]
     * @return array{r: float, how: string}|null
     */
    public static function of(array $bars, string $side, float $entry, float $stop, ?float $target, int $entryMs, int $exitMs, float $ruleR, float $mult): ?array
    {
        $risk = abs($entry - $stop);
        if ($risk <= 0.0 || $bars === []) {
            return null;
        }
        if ($mult === 1.0) {  // as written: the rule's own trade, fees included
            return ['r' => round($ruleR, 3), 'how' => 'rule_exit'];
        }
        $dir = $side === 'long' ? 1 : -1;
        $own = $entry - $dir * $mult * $risk;
        $hit = fn (array $b): bool => $dir === 1 ? (float) $b[3] <= $own : (float) $b[2] >= $own;
        $from = intdiv($entryMs, 60_000) * 60_000;
        $exitBar = intdiv($exitMs, 60_000) * 60_000;
        $ruleStopped = $ruleR <= -0.95;
        $last = null;

        foreach ($bars as $b) {
            $ms = (int) $b[0];
            if ($ms < $from) {
                continue;
            }
            if ($hit($b)) {
                return ['r' => round(-$mult, 3), 'how' => 'stop'];
            }
            $last = $b;
            if ($ms >= $exitBar && ($mult <= 1.0 || ! $ruleStopped)) {
                return ['r' => round($ruleR, 3), 'how' => 'rule_exit'];
            }
            if ($ms > $exitBar && $target !== null && ($dir === 1 ? (float) $b[2] >= $target : (float) $b[3] <= $target)) {
                return ['r' => round($dir * ($target - $entry) / $risk, 3), 'how' => 'target'];
            }
        }

        return $last === null ? null : ['r' => round($dir * ((float) $last[4] - $entry) / $risk, 3), 'how' => 'end'];
    }
}
