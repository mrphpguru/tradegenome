<?php

namespace App\Domain\Validation\Strategy;

/**
 * Translates a wizard draft's friendly rule shape into the engine's ruleset JSON — the single
 * DSL the whole validation pipeline consumes. The trader never sees this JSON; the wizard edits
 * a friendly structure and this is the one bridge to the engine.
 *
 * Friendly shape:
 *   indicators: [ {fn, input, period} ]
 *   entry:      { mode: 'all'|'any', conditions: [ {left, op, right} ] }
 *   exit:       { signal: {mode, conditions:[…]}, stop:{type,…}, target:{type,…}, time:{enabled,bars} }
 */
final class DraftRulesetTransformer
{
    /** @param array<string,mixed> $rules */
    public function toEngineRuleset(array $rules, string $direction): array
    {
        $out = ['direction' => $direction === 'bear' ? 'bear' : 'bull'];

        $indicators = [];
        foreach ($rules['indicators'] ?? [] as $ind) {
            $fn = strtolower((string) ($ind['fn'] ?? ''));
            if ($fn === '') {
                continue;
            }
            $name = $this->indicatorName($fn, $ind['period'] ?? null);
            $spec = ['fn' => $fn];
            if ($fn !== 'vwap') {
                $spec['input'] = strtolower((string) ($ind['input'] ?? 'close'));
                $spec['period'] = (int) ($ind['period'] ?? 0);
            }
            $indicators[$name] = $spec;
        }
        if ($indicators !== []) {
            $out['indicators'] = $indicators;
        }

        $entry = $rules['entry'] ?? [];
        $out['entry'] = [($entry['mode'] ?? 'all') => $this->conditions($entry['conditions'] ?? [])];

        $exit = $this->exit($rules['exit'] ?? []);
        if ($exit !== []) {
            $out['exit'] = $exit;
        }

        return $out;
    }

    /** Derived indicator name, e.g. ema5 / atr14 / vwap. */
    public function indicatorName(string $fn, $period): string
    {
        return $fn === 'vwap' ? 'vwap' : $fn.(int) $period;
    }

    private function exit(array $exit): array
    {
        $out = [];

        $signal = $exit['signal'] ?? [];
        $signalConditions = $this->conditions($signal['conditions'] ?? []);
        if ($signalConditions !== []) {
            $out['signal'] = [($signal['mode'] ?? 'any') => $signalConditions];
        }

        foreach (['stop', 'target'] as $barrier) {
            $b = $exit[$barrier] ?? [];
            $type = $b['type'] ?? 'none';
            if ($type === 'points' && isset($b['value'])) {
                $out[$barrier] = ['points' => (float) $b['value']];
            } elseif ($type === 'pct' && isset($b['value'])) {
                $out[$barrier] = ['pct' => (float) $b['value']];
            } elseif ($type === 'atr' && ! empty($b['ref'])) {
                $out[$barrier] = ['atr' => (string) $b['ref'], 'mult' => (float) ($b['mult'] ?? 1)];
            }
        }

        if (! empty($exit['time']['enabled']) && ! empty($exit['time']['bars'])) {
            $out['time'] = ['bars' => (int) $exit['time']['bars']];
        }

        return $out;
    }

    /** @return array<int,array<string,mixed>> */
    private function conditions(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            $left = trim((string) ($row['left'] ?? ''));
            $op = trim((string) ($row['op'] ?? ''));
            $right = $row['right'] ?? '';
            if ($left === '' || $op === '' || $right === '') {
                continue;
            }
            $comparison = [
                'left' => $left,
                'op' => $op,
                'right' => is_numeric($right) ? $right + 0 : (string) $right,
            ];

            // "N consecutive bars where …" — e.g. two closes below ema5.
            if (! empty($row['consecutive']) && (int) ($row['bars'] ?? 0) > 0) {
                $out[] = ['consecutive' => ['bars' => (int) $row['bars'], 'condition' => $comparison]];
            } else {
                $out[] = $comparison;
            }
        }

        return $out;
    }
}
