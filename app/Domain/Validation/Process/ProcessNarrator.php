<?php

namespace App\Domain\Validation\Process;

/**
 * Turns Strategy-Process steps into both the technical line (close < rej.low) and a plain-English
 * gloss ("Enter short the moment the close drops below «rej»'s low"). A small deterministic,
 * compositional narrator — not an LLM: any comparison becomes operand + verb + operand, with a
 * few heuristic niceties (candle colour, "no touch", anchor refs). Shared by the Strategy Builder
 * (live, as the trader edits) and the Detail page (read-only). Direction is passed as a string so
 * either caller can use it. Pure.
 */
final class ProcessNarrator
{
    /** Technical rendering of a condition tree, e.g. "close < open AND close < rej.low". */
    public function condition(array $cond): string
    {
        $mode = isset($cond['any']) ? 'any' : 'all';
        $glue = $mode === 'any' ? ' OR ' : ' AND ';
        $parts = array_map(
            fn ($c) => trim(($c['left'] ?? '').' '.$this->opSymbol((string) ($c['op'] ?? '')).' '.(string) ($c['right'] ?? '')),
            $cond[$mode] ?? [],
        );

        return $parts === [] ? '—' : implode($glue, $parts);
    }

    /** Technical rendering of a risk plan, e.g. "Stop = previous.high · Target = 1 : 6". */
    public function risk(array $risk): string
    {
        $bits = [];
        if (isset($risk['stop'])) {
            $s = $risk['stop'];
            $bits[] = 'Stop = '.(isset($s['anchor']) ? $s['anchor'].'.'.($s['field'] ?? 'high') : (isset($s['pct']) ? $s['pct'].'%' : (isset($s['points']) ? $s['points'].' pts' : '—')));
        }
        if (isset($risk['target'])) {
            $t = $risk['target'];
            $bits[] = 'Target = '.(isset($t['r_multiple']) ? '1 : '.$t['r_multiple'] : (isset($t['pct']) ? $t['pct'].'%' : (isset($t['points']) ? $t['points'].' pts' : '—')));
        }

        return $bits === [] ? '—' : implode('  ·  ', $bits);
    }

    /** Plain-English gloss of a step. $kind is the StepKind value (wait_for / mark / enter_when). */
    public function narrate(string $kind, array $cond, string $direction, ?string $anchor = null): string
    {
        $mode = isset($cond['any']) ? 'any' : 'all';
        $phrases = $this->joinPhrases(array_map(fn ($c) => $this->phrase($c), $cond[$mode] ?? []), $mode === 'any' ? 'or' : 'and');

        return match ($kind) {
            'wait_for' => 'Wait until '.$phrases.'.',
            'mark' => 'Mark the candle where '.$phrases.' — call it «'.($anchor ?: 'anchor').'».',
            'enter_when' => 'Enter '.($direction === 'bear' ? 'short' : 'long').' the moment '.$phrases.'.',
            default => ucfirst($phrases).'.',
        };
    }

    public function narrateRisk(array $risk): string
    {
        $bits = [];
        if (isset($risk['stop']['anchor'])) {
            $a = $risk['stop']['anchor'];
            $where = $a === 'previous' ? "the previous candle's {$risk['stop']['field']}" : "«{$a}»'s {$risk['stop']['field']}";
            $bits[] = "park the stop just beyond {$where}";
        } elseif (isset($risk['stop']['pct'])) {
            $bits[] = "stop {$risk['stop']['pct']}% away";
        } elseif (isset($risk['stop']['points'])) {
            $bits[] = "stop {$risk['stop']['points']} points away";
        }
        if (isset($risk['target']['r_multiple'])) {
            $bits[] = "aim for {$risk['target']['r_multiple']}× the risk (a 1:{$risk['target']['r_multiple']} reward)";
        } elseif (isset($risk['target']['pct'])) {
            $bits[] = "target {$risk['target']['pct']}%";
        } elseif (isset($risk['target']['points'])) {
            $bits[] = "target {$risk['target']['points']} points";
        }

        return $bits === [] ? '' : ucfirst(implode('; ', $bits)).'.';
    }

    /**
     * Just the joined English of a condition tree (no step frame) — for callers that supply their
     * own lead-in ("Enter long when …", "Exit when …"). Empty string when nothing is filled in.
     */
    public function clause(array $cond): string
    {
        $mode = isset($cond['any']) ? 'any' : 'all';
        $phrases = array_values(array_filter(array_map(fn ($c) => $this->phrase($c), $cond[$mode] ?? [])));

        return $phrases === [] ? '' : $this->joinPhrases($phrases, $mode === 'any' ? 'or' : 'and');
    }

    /** @param string[] $phrases */
    private function joinPhrases(array $phrases, string $glue): string
    {
        $phrases = array_values(array_filter($phrases));
        if ($phrases === []) {
            return 'the condition holds';
        }
        if (count($phrases) === 1) {
            return $phrases[0];
        }
        $last = array_pop($phrases);

        return implode(', ', $phrases).' '.$glue.' '.$last;
    }

    private function phrase(array $c): string
    {
        $left = (string) ($c['left'] ?? '');
        $op = (string) ($c['op'] ?? '');
        $right = (string) ($c['right'] ?? '');

        if ($left === '' || $op === '' || $right === '') {
            return ''; // half-typed condition in the live builder — skip it quietly
        }
        // Consecutive-bar streak (wizard exit signals): "for N bars in a row, …".
        $prefix = ! empty($c['consecutive']) && ! empty($c['bars']) ? "for {$c['bars']} bars in a row, " : '';
        if ($prefix !== '') {
            return $prefix.$this->phrase(['left' => $left, 'op' => $op, 'right' => $right]);
        }
        if ($left === 'close' && $right === 'open') {
            return $op === 'lt' ? 'the candle is red (closes below its open)' : ($op === 'gt' ? 'the candle is green (closes above its open)' : 'close '.$this->opSymbol($op).' open');
        }
        if ($left === 'low' && in_array($op, ['gt', 'gte'], true) && ! is_numeric($right)) {
            return "the low stays above {$right} (price isn't touching it)";
        }
        if ($left === 'high' && in_array($op, ['lt', 'lte'], true) && ! is_numeric($right)) {
            return "the high stays below {$right} (price isn't touching it)";
        }

        return $this->operandEnglish($left).' '.$this->verbEnglish($op).' '.$this->operandEnglish($right);
    }

    private function operandEnglish(string $name): string
    {
        if (is_numeric($name)) {
            return $name;
        }
        if (str_contains($name, '.')) {
            [$anchor, $field] = explode('.', $name, 2);

            return $anchor === 'previous' ? "the previous candle's {$field}" : ($anchor === 'entry' ? "the entry candle's {$field}" : "«{$anchor}»'s {$field}");
        }

        return match ($name) {
            'open' => 'the open', 'high' => 'the high', 'low' => 'the low', 'close' => 'the close', 'volume' => 'volume',
            default => $name,
        };
    }

    private function verbEnglish(string $op): string
    {
        return match ($op) {
            'gt' => 'rises above', 'lt' => 'drops below', 'gte' => 'is at or above', 'lte' => 'is at or below',
            'crosses_above' => 'crosses above', 'crosses_below' => 'crosses below', default => $op,
        };
    }

    private function opSymbol(string $op): string
    {
        return match ($op) {
            'gt' => '>', 'lt' => '<', 'gte' => '≥', 'lte' => '≤',
            'crosses_above' => 'crosses above', 'crosses_below' => 'crosses below', default => $op,
        };
    }
}
