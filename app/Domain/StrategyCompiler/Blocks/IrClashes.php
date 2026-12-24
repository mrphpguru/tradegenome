<?php

namespace App\Domain\StrategyCompiler\Blocks;

/**
 * Lines in one Which-way box that can never be true together (owner 23 Dec 2026: "RSI 1H above 52" and "RSI 1H below 32"
 * in one box gave a test with 0 trades). A block opts in with "one_side" in the vocabulary: {side: <its above/below
 * param>, level?: <its threshold param>}. Two lines of the same block with every other setting equal clash when one asks
 * above and the other below, and the above-threshold is not under the below-threshold (no threshold: the same line, so
 * always). "With the trade" reads as above in a Buy box and below in a Sell box. Library piece for every market.
 */
final class IrClashes
{
    public function __construct(private readonly Vocabulary $vocabulary, private readonly IrRenderer $renderer) {}

    /**
     * @return list<array{way: int, a: int, b: int, text: string, fix: ?array<string, mixed>, fix_words: ?string}>
     */
    public function of(array $ir): array
    {
        $out = [];
        foreach ($ir['ways'] ?? [] as $w => $way) {
            $lines = $way['all'] ?? [];
            foreach ($lines as $i => $a) {
                foreach (array_slice($lines, $i + 1, null, true) as $j => $b) {
                    $up = $this->clash($a, $b, (string) ($way['side'] ?? 'any'));
                    if ($up === null) {
                        continue;
                    }
                    [$hi, $lo] = $up === 'a' ? [$i, $j] : [$j, $i];
                    $fix = $this->split($ir, $w, $hi, $lo);
                    $out[] = ['way' => $w, 'a' => $i, 'b' => $j,
                        'text' => '“'.$this->renderer->words($a, $ir, true).'” and “'.$this->renderer->words($b, $ir, true).'” can\'t both be true at the same moment, so this box never trades.',
                        'fix' => $fix,
                        'fix_words' => $fix === null ? null : implode('; ', array_map(fn ($l) => $l['label'].' '.$l['text'], $this->renderer->wayWords($fix, false, true))).'.'];
                }
            }
        }

        return $out;
    }

    /** 'a' when line a is the "above" one of a clashing pair, 'b' when b is, null when they can both be true. */
    private function clash(array $a, array $b, string $boxSide): ?string
    {
        if (($a['block'] ?? null) !== ($b['block'] ?? null)) {
            return null;
        }
        $def = $this->vocabulary->block((string) $a['block']);
        $one = $def['one_side'] ?? null;
        if (! is_array($one)) {
            return null;
        }
        $pa = $this->params($def, $a['params'] ?? []);
        $pb = $this->params($def, $b['params'] ?? []);
        $sk = $one['side'];
        $lk = $one['level'] ?? null;
        $sa = $this->side((string) ($pa[$sk] ?? ''), $boxSide);
        $sb = $this->side((string) ($pb[$sk] ?? ''), $boxSide);
        if ($sa === null || $sb === null || $sa === $sb) {
            return null;
        }
        $rest = fn ($p) => array_diff_key($p, array_flip(array_filter([$sk, $lk])));
        if ($rest($pa) != $rest($pb)) {
            return null;
        }
        [$up, $down] = $sa === 'above' ? [$pa, $pb] : [$pb, $pa];
        if ($lk !== null) {
            $hi = $up[$lk] ?? null;
            $lo = $down[$lk] ?? null;
            $never = is_numeric($hi) && is_numeric($lo) ? (float) $hi >= (float) $lo : $hi === $lo;
            if (! $never) {
                return null;
            }
        }

        return $sa === 'above' ? 'a' : 'b';
    }

    private function side(string $v, string $boxSide): ?string
    {
        return match (true) {
            in_array($v, ['above', 'below'], true) => $v,
            $v === 'with_direction' && $boxSide === 'long' => 'above',
            $v === 'with_direction' && $boxSide === 'short' => 'below',
            default => null,
        };
    }

    private function params(array $def, array $p): array
    {
        foreach ($def['params'] as $k => $s) {
            if (! array_key_exists($k, $p) && array_key_exists('default', $s)) {
                $p[$k] = $s['default'];
            }
        }
        ksort($p);

        return $p;
    }

    /**
     * The likely meaning of a Buy-if or Sell-if box holding "above X" and "below Y": buy when above, sell when below. The
     * box keeps its own side's line; a new box for the other side gets the other line, both with the box's other lines.
     * A Trade-if / Only-if box becomes one Buy-if and one Sell-if box.
     */
    private function split(array $ir, int $w, int $above, int $below): ?array
    {
        $way = $ir['ways'][$w];
        $side = $way['side'] ?? 'any';
        $others = array_values(array_diff_key($way['all'], [$above => true, $below => true]));
        $sk = fn (array $line) => $this->vocabulary->block((string) $line['block'])['one_side']['side'];
        $up = $way['all'][$above];
        $down = $way['all'][$below];
        $up['params'][$sk($up)] = 'above';  // "with the trade" would flip its meaning in another box
        $down['params'][$sk($down)] = 'below';
        $boxes = ['long' => ['side' => 'long', 'all' => array_merge($others, [$up])], 'short' => ['side' => 'short', 'all' => array_merge($others, [$down])]];
        if ($side === 'any') {  // a Trade-if / Only-if box (owner 24 Dec 2026, draft 47): it becomes a Buy-if and a Sell-if box
            unset($ir['ways'][$w]);
            $ir['ways'] = array_values($ir['ways']);
            $ir['side'] = 'both';
        } else {
            $ir['ways'][$w] = $boxes[$side];
        }
        foreach ($side === 'any' ? ['long', 'short'] : [$side === 'long' ? 'short' : 'long'] as $other) {
            $put = false;
            foreach ($ir['ways'] as $k => $x) {
                if (($x['side'] ?? null) === $other && ($x['all'] ?? []) === []) {  // the page's empty box takes it
                    $ir['ways'][$k] = $boxes[$other];
                    $put = true;
                    break;
                }
            }
            if (! $put) {
                $ir['ways'][] = $boxes[$other];
            }
        }

        return $ir;
    }
}
