<?php

namespace App\Domain\Validation\Process;

/**
 * Turns Strategy-Process conditions into both the technical line (close < rej.low) and a plain-
 * English gloss ("price closes below «rej»'s low"). A small deterministic, compositional narrator
 * — not an LLM. Shared by the Strategy Builder + the wizard Rules step (live, as the trader edits)
 * and the Detail page (read-only), so the phrasing is identical everywhere. Pure.
 *
 * Phrasing rules: a static comparison reads "is above/below" (not "rises", which would imply
 * movement); `close` reads "price closes above/below"; runs of the same operand+operator collapse
 * ("price closes above ema5, ema20 and ema50"); plus heuristics for candle colour, "no touch", and
 * consecutive-bar streaks.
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
        $phrases = $this->phrasesOf($cond);
        $joined = $phrases === [] ? 'the condition holds' : $this->joinList($phrases, isset($cond['any']) ? 'or' : 'and');

        return match ($kind) {
            'wait_for' => 'Wait until '.$joined.'.',
            'mark' => 'Mark the candle where '.$joined.' — call it «'.($anchor ?: 'anchor').'».',
            'enter_when' => 'Enter '.($direction === 'bear' ? 'short' : 'long').' the moment '.$joined.'.',
            default => ucfirst($joined).'.',
        };
    }

    /** Just the joined English of a condition tree (no step frame). Empty when nothing is filled in. */
    public function clause(array $cond): string
    {
        $phrases = $this->phrasesOf($cond);

        return $phrases === [] ? '' : $this->joinList($phrases, isset($cond['any']) ? 'or' : 'and');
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
     * Condition list → collapsed English phrases. Consecutive "plain" comparisons that share the
     * same operand+operator merge into one ("price closes above ema5, ema20 and ema50"); special
     * shapes (candle colour, no-touch, streaks) are narrated individually.
     *
     * @return string[]
     */
    private function phrasesOf(array $cond): array
    {
        $mode = isset($cond['any']) ? 'any' : 'all';
        $items = array_values($cond[$mode] ?? []);
        $glue = $mode === 'any' ? 'or' : 'and';

        $out = [];
        $i = 0;
        $n = count($items);
        while ($i < $n) {
            $c = $items[$i];
            if (! $this->isPlain($c)) {
                $p = $this->phrase($c);
                if ($p !== '') {
                    $out[] = $p;
                }
                $i++;

                continue;
            }
            $left = (string) $c['left'];
            $op = (string) $c['op'];
            $rights = [$this->operandEnglish((string) $c['right'])];
            $j = $i + 1;
            while ($j < $n && $this->isPlain($items[$j]) && (string) ($items[$j]['left'] ?? '') === $left && (string) ($items[$j]['op'] ?? '') === $op) {
                $rights[] = $this->operandEnglish((string) $items[$j]['right']);
                $j++;
            }
            $out[] = $this->subject($left).' '.$this->verb($left, $op).' '.$this->joinList($rights, $glue);
            $i = $j;
        }

        return $out;
    }

    /** A "plain" comparison is one with no special phrasing — so it can collapse with its siblings. */
    private function isPlain(array $c): bool
    {
        if (! empty($c['term'])) {
            return false; // a Glossary term — narrated as "a «name» candle"
        }

        $left = (string) ($c['left'] ?? '');
        $op = (string) ($c['op'] ?? '');
        $right = (string) ($c['right'] ?? '');

        if ($left === '' || $op === '' || $right === '' || ! empty($c['consecutive'])) {
            return false;
        }
        if ($left === 'close' && $right === 'open') {
            return false; // candle colour
        }
        if ($left === 'low' && in_array($op, ['gt', 'gte'], true) && ! is_numeric($right)) {
            return false; // "no touch"
        }
        if ($left === 'high' && in_array($op, ['lt', 'lte'], true) && ! is_numeric($right)) {
            return false;
        }

        return true;
    }

    private function phrase(array $c): string
    {
        if (! empty($c['term'])) {
            return "it's a «{$c['term']}» candle";
        }

        $left = (string) ($c['left'] ?? '');
        $op = (string) ($c['op'] ?? '');
        $right = (string) ($c['right'] ?? '');

        if ($left === '' || $op === '' || $right === '') {
            return '';
        }
        if (! empty($c['consecutive']) && ! empty($c['bars'])) {
            return "for {$c['bars']} bars in a row, ".$this->phrase(['left' => $left, 'op' => $op, 'right' => $right]);
        }
        if ($left === 'close' && $right === 'open') {
            return $op === 'lt' ? 'the candle is red (closes below its open)' : ($op === 'gt' ? 'the candle is green (closes above its open)' : 'price '.$this->verb('close', $op).' the open');
        }
        if ($left === 'low' && in_array($op, ['gt', 'gte'], true) && ! is_numeric($right)) {
            return "the low stays above {$right} (price isn't touching it)";
        }
        if ($left === 'high' && in_array($op, ['lt', 'lte'], true) && ! is_numeric($right)) {
            return "the high stays below {$right} (price isn't touching it)";
        }

        return $this->subject($left).' '.$this->verb($left, $op).' '.$this->operandEnglish($right);
    }

    /** The grammatical subject of a comparison — "price" for the close, otherwise the operand. */
    private function subject(string $left): string
    {
        return $left === 'close' ? 'price' : $this->operandEnglish($left);
    }

    /** A static comparison verb — "is above" (never "rises above"); "closes above/below" for the close. */
    private function verb(string $left, string $op): string
    {
        if ($op === 'crosses_above') {
            return 'crosses above';
        }
        if ($op === 'crosses_below') {
            return 'crosses below';
        }
        if ($left === 'close') {
            return match ($op) {
                'gt' => 'closes above', 'lt' => 'closes below', 'gte' => 'closes at or above', 'lte' => 'closes at or below', default => $op,
            };
        }

        return match ($op) {
            'gt' => 'is above', 'lt' => 'is below', 'gte' => 'is at or above', 'lte' => 'is at or below', default => $op,
        };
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

    /** @param string[] $items */
    private function joinList(array $items, string $glue): string
    {
        $items = array_values(array_filter($items));
        if ($items === []) {
            return '';
        }
        if (count($items) === 1) {
            return $items[0];
        }
        $last = array_pop($items);

        return implode(', ', $items).' '.$glue.' '.$last;
    }

    private function opSymbol(string $op): string
    {
        return match ($op) {
            'gt' => '>', 'lt' => '<', 'gte' => '≥', 'lte' => '≤',
            'crosses_above' => 'crosses above', 'crosses_below' => 'crosses below', default => $op,
        };
    }
}
