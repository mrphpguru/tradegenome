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
 *   session:    { enterAfter:'HH:MM', noEntryAfter:'HH:MM', squareOffAt:'HH:MM' }  (intraday only)
 *
 * Session timing is a trader concept (a clock), never a DSL operand. It compiles down to the
 * engine's `time` series (HHMM ints): entry gates are ANDed onto entry regardless of entry mode;
 * the square-off is OR-folded into the exit signal so any exit reason still fires.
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

        $session = $this->sessionGates($rules['session'] ?? []);

        $entry = $rules['entry'] ?? [];
        $entryMode = ($entry['mode'] ?? 'all') === 'any' ? 'any' : 'all';
        $entryConditions = $this->conditions($entry['conditions'] ?? []);
        $out['entry'] = $this->applyEntryGates($entryMode, $entryConditions, $session);

        $exit = $this->exit($rules['exit'] ?? []);
        if ($session['squareOffAt'] !== null) {
            $exit = $this->foldSquareOff($exit, $session['squareOffAt']);
        }
        if ($exit !== []) {
            $out['exit'] = $exit;
        }

        return $out;
    }

    /**
     * Time gates are a session-wide constraint, so they must hold on every entry. When the entry
     * mode is ANY we wrap the user's conditions in their own group first, then AND the gates on,
     * otherwise a single price trigger could fire before 09:30.
     */
    private function applyEntryGates(string $mode, array $conditions, array $session): array
    {
        $gates = [];
        if ($session['enterAfter'] !== null) {
            $gates[] = ['left' => 'time', 'op' => 'gte', 'right' => $session['enterAfter']];
        }
        if ($session['noEntryAfter'] !== null) {
            $gates[] = ['left' => 'time', 'op' => 'lte', 'right' => $session['noEntryAfter']];
        }

        if ($gates === []) {
            return [$mode => $conditions];
        }

        $core = $mode === 'all' ? $conditions : [['any' => $conditions]];

        return ['all' => array_merge($core, $gates)];
    }

    /** OR the square-off time onto whatever else exits the trade. */
    private function foldSquareOff(array $exit, int $hhmm): array
    {
        $timeExit = ['left' => 'time', 'op' => 'gte', 'right' => $hhmm];

        $exit['signal'] = isset($exit['signal'])
            ? ['any' => [$exit['signal'], $timeExit]]
            : ['any' => [$timeExit]];

        return $exit;
    }

    /** @return array{enterAfter:?int,noEntryAfter:?int,squareOffAt:?int} */
    private function sessionGates(array $session): array
    {
        return [
            'enterAfter' => $this->hhmm($session['enterAfter'] ?? null),
            'noEntryAfter' => $this->hhmm($session['noEntryAfter'] ?? null),
            'squareOffAt' => $this->hhmm($session['squareOffAt'] ?? null),
        ];
    }

    /** 'HH:MM' clock time → HHMM int (09:30 → 930, 15:15 → 1515). */
    private function hhmm(?string $time): ?int
    {
        if (! filled($time) || ! str_contains((string) $time, ':')) {
            return null;
        }
        [$h, $m] = array_pad(explode(':', (string) $time, 2), 2, '0');

        return ((int) $h) * 100 + (int) $m;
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
            // A typed number (e.g. rsi > 30) takes precedence over the series picker.
            $right = filled($row['rightNum'] ?? null) ? $row['rightNum'] : ($row['right'] ?? '');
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
