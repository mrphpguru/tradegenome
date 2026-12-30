<?php

namespace App\Domain\StrategyCompiler\Blocks;

use App\Domain\MarketData\Sessions\SessionCatalog;

/**
 * The rule as a picture (mockup 118, owner 17 Dec 2026: "what AI did … we need to visualise it, put it in image"): a
 * sketch drawn from the rule's own steps, one small drawing per block, so it always shows what will be tested. Not a
 * chart of real prices: the real chart (BuilderChart) shows that. A step or level the rule points at but does not
 * have is drawn red and dashed.
 *
 * picture() returns ['w', 'h', 'shapes' => list of shapes, 'side' => 'buy'|'sell', 'missing' => bool]; each shape is
 * ['t' => rect|line|path|text|dot|num|candle, ..., 'tone' => ink|ink2|accent|box|go|stop|up|dn|miss].
 */
class RulePicture
{
    private const W = 560;

    private const H = 270;

    private const X0 = 30;

    private const X1 = 545;

    private const MID = 140;

    private const AMP = 50;

    private array $shapes = [];

    /** @var array<string, array{hi: float, lo: float}> price levels (sketch y) of the steps drawn so far */
    private array $levels = [];

    private float $x = self::X0;

    private float $y = self::MID;

    private int $sg = 1;

    private ?array $signal = null;

    private bool $missing = false;

    private array $ids = [];

    /** @var array<int, list<array{item: string, name: string, clock: ?array}>> step index => its marked levels */
    private array $marks = [];

    /** @var array<int, string> step index => the named session it uses */
    private array $names = [];

    public function __construct(private readonly Vocabulary $vocabulary) {}

    public function picture(array $ir): array
    {
        $this->shapes = $this->levels = [];
        $this->missing = false;
        $this->signal = null;
        $this->ids = array_column($ir['setup'] ?? [], 'id');
        $this->names = [];
        $this->marks = [];
        foreach ($ir['setup'] ?? [] as $k => $s) {  // marked sessions sit at today's clock times (SB-4, owner 18 Dec 2026)
            if (($s['block'] ?? '') !== 'marks') {
                continue;
            }
            foreach ($s['params']['items'] ?? [] as $it) {
                $c = str_starts_with((string) $it, 'session:') ? SessionCatalog::clock(['session' => substr((string) $it, 8)], (string) ($ir['tz'] ?? 'UTC')) : null;
                $this->marks[$k][] = ['item' => (string) $it, 'name' => MarkCatalog::name((string) $it), 'clock' => $c];
            }
            $clocks = array_values(array_filter(array_column($this->marks[$k] ?? [], 'clock')));
            if ($clocks !== []) {
                $ir['setup'][$k]['window'] = ['from' => $clocks[0]['from'], 'to' => end($clocks)['to']];
            }
        }
        foreach ($ir['setup'] ?? [] as $k => $s) {  // a named session is drawn at today's clock times in the rule's zone
            if (isset($s['window']['session'])) {
                $this->names[$k] = (string) (SessionCatalog::namedWindow((string) $s['window']['session'])['name'] ?? $s['window']['session']);
                $c = SessionCatalog::clock($s['window'], (string) ($ir['tz'] ?? 'UTC'));
                if ($c !== null) {
                    $ir['setup'][$k]['window'] = $c;
                } else {
                    unset($ir['setup'][$k]['window']);
                }
            }
        }
        $this->sg = $this->side($ir);
        $slots = $this->slots($ir);
        $this->x = self::X0;
        $this->y = self::MID + 20 * $this->sg;
        foreach ($ir['setup'] ?? [] as $i => $s) {
            [$a, $b] = $slots[$i];
            $this->walk($a);
            $this->step($i, $s, $a, $b);
        }
        $this->trade($ir);
        $this->axis($ir, $slots);

        return ['w' => self::W, 'h' => self::H, 'shapes' => $this->shapes, 'side' => $this->sg === 1 ? 'buy' : 'sell', 'missing' => $this->missing];
    }

    // ---- where each step sits -----------------------------------------------------------------------------------------

    /** x ranges: steps with a window follow the clock, the others a fixed width after the step before. */
    private function slots(array $ir): array
    {
        $steps = $ir['setup'] ?? [];
        $times = [];
        $span2 = [];  // per step: [from, to] in minutes on one running clock (a window past midnight keeps going)
        $prev = null;
        foreach ($steps as $k => $s) {
            if (isset($s['window']['from'], $s['window']['to'])) {
                $f = $this->min($s['window']['from']);
                if ($prev !== null && $f < $prev - 360) {
                    $f += 1440;
                }
                $t = $this->min($s['window']['to']) + (int) floor(($f) / 1440) * 1440;
                if ($t <= $f) {
                    $t += 1440;
                }
                $kind = $this->vocabulary->block($s['block'])['kind'] ?? 'event';
                $span2[$k] = [$f, $t];
                $times[] = $f;
                $times[] = $kind === 'window' ? $t : min($t, $f + 90);  // an event's long window does not stretch the picture
                $prev = $f;
            }
        }
        $span = self::X1 - self::X0 - 170;  // room for the trade after the last step
        $out = [];
        if ($times !== []) {
            $lo = min($times) - 30;
            $hi = max(max($times), $lo + 90);
            $px = fn ($m) => self::X0 + ($m - $lo) / ($hi - $lo) * $span;
            $last = self::X0;
            foreach ($steps as $k => $s) {
                if (isset($span2[$k])) {
                    [$f, $t] = $span2[$k];
                    $a = max($last, $px($f));
                    $kind = $this->vocabulary->block($s['block'])['kind'] ?? 'event';
                    $b = $kind === 'window' ? max($a + 40, $px($t)) : min($a + 90, max($a + 50, $px($t)));
                } else {
                    $a = $last + 10;
                    $b = $a + 70;
                }
                $out[] = [$a, min($b, self::X1 - 160)];
                $last = min($b, self::X1 - 160);
            }

            return $out;
        }
        $n = max(1, count($steps));
        foreach ($steps as $i => $s) {
            $out[] = [self::X0 + 20 + $i * $span / $n, self::X0 + 20 + ($i + 1) * $span / $n - 10];
        }

        return $out;
    }

    // ---- the steps ----------------------------------------------------------------------------------------------------

    private function step(int $i, array $s, float $a, float $b): void
    {
        $p = $s['params'] ?? [];
        $n = $i + 1;
        match ($s['block']) {
            'box' => $this->box($s['id'], $a, $b, $n, 'box', $this->names[$i] ?? null),
            'marks' => $this->markLevels($s['id'], $this->marks[$i] ?? [], $s['window'] ?? null, $a, $b, $n),
            'candle_pair' => $this->pair($s['id'], $a, $b, $n),
            'trend' => $this->trend($s['id'], $a, $b, $n),
            'pullback' => $this->pullback($s['id'], $a, $b, $n),
            'break' => $this->breakOf($this->level($p['level'] ?? '', $a), $a, $b, $n),
            'sweep' => $this->sweep($this->level($this->sweptSide((string) ($p['level'] ?? '')), $a), $a, $b, $n),
            'ema' => $this->ema($a, $b, $n, (int) ($p['period'] ?? 20), (string) ($p['condition'] ?? '')),
            'fvg' => $this->fvg($s['id'], $a, $b, $n),
            'structure_shift' => $this->shift($a, $b, $n),
            'candle' => $this->candleStep($a, $b, $n, (string) ($p['pattern'] ?? 'close_with_direction')),
            default => $this->num($n, ($a + $b) / 2, $this->y - 30),
        };
    }

    private function box(string $id, float $a, float $b, int $n, string $word, ?string $session = null): void
    {
        if ($session !== null) {
            $this->shapes[] = ['t' => 'text', 'x' => $a, 'y' => self::MID + self::AMP * 0.55 + 32, 's' => $session, 'tone' => 'ink'];
        }
        $hi = self::MID - self::AMP * 0.55;
        $lo = self::MID + self::AMP * 0.55;
        $this->shapes[] = ['t' => 'rect', 'x' => $a, 'y' => $hi, 'w' => $b - $a, 'h' => $lo - $hi, 'tone' => 'box'];
        $this->zigzag($a, $b, $hi + 8, $lo - 8, 5);
        $this->ext($b, $hi, 'accent');
        $this->ext($b, $lo, 'accent');
        $this->shapes[] = ['t' => 'text', 'x' => $a + 4, 'y' => $hi - 6, 's' => "{$word} high", 'tone' => 'accent'];
        $this->shapes[] = ['t' => 'text', 'x' => $a + 4, 'y' => $lo + 15, 's' => "{$word} low", 'tone' => 'accent'];
        $this->levels[$id] = ['hi' => $hi, 'lo' => $lo];
        $this->num($n, ($a + $b) / 2, self::MID);
    }

    /**
     * Mark levels: each marked session a box at its own time with its name, each earlier level a dashed band; a later
     * sweep or break of this step watches all of them (drawn as the outermost high and low).
     */
    private function markLevels(string $id, array $marks, ?array $win, float $a, float $b, int $n): void
    {
        $hi = self::MID - self::AMP * 0.55;
        $lo = self::MID + self::AMP * 0.55;
        $from = isset($win['from']) ? $this->min($win['from']) : 0;
        $to = isset($win['to']) ? $this->min($win['to']) : 0;
        $to += $to <= $from ? 1440 : 0;
        $sess = array_values(array_filter($marks, fn ($m) => $m['clock'] !== null));
        foreach ($sess as $j => $m) {
            $f = $this->min($m['clock']['from']);
            $t = $this->min($m['clock']['to']);
            $f += $f < $from ? 1440 : 0;
            $t += $t <= $f ? 1440 : 0;
            $x1 = $a + ($f - $from) / max(1, $to - $from) * ($b - $a);
            $x2 = $a + ($t - $from) / max(1, $to - $from) * ($b - $a);
            $d = $j % 2 ? 7 : 0;  // neighbouring boxes at slightly different prices, as two real ranges
            $this->shapes[] = ['t' => 'rect', 'x' => $x1, 'y' => $hi + $d, 'w' => max(8, $x2 - $x1 - 2), 'h' => $lo - $hi - $d, 'tone' => 'box'];
            $this->zigzag($x1, $x2 - 2, $hi + $d + 8, $lo - 8, 3);
            $this->shapes[] = ['t' => 'text', 'x' => $x1 + 2, 'y' => $hi - 6 - 15 * (count($sess) - 1 - $j), 's' => ($j + 1).' '.$m['name'], 'tone' => 'accent'];  // names stacked, never on top of each other
        }
        $k = 0;
        foreach ($marks as $m) {
            if ($m['clock'] !== null) {
                continue;
            }
            $y1 = $hi - 10 - 8 * $k;
            $y2 = $lo + 10 + 8 * $k;
            if (! str_starts_with($m['item'], 'lvl:')) {  // a one-price mark (open line, round numbers): one named line
                $y = $hi - 20 - 15 * count($sess) - 16 * $k;  // above the session names
                $this->shapes[] = ['t' => 'line', 'x1' => self::X0, 'y1' => $y, 'x2' => self::X1, 'y2' => $y, 'tone' => 'accent', 'dash' => '2 3'];
                $this->shapes[] = ['t' => 'text', 'x' => self::X0, 'y' => $y - 4, 's' => ucfirst($m['name']), 'tone' => 'accent'];
                $k++;

                continue;
            }
            $this->shapes[] = ['t' => 'line', 'x1' => self::X0, 'y1' => $y1, 'x2' => self::X1, 'y2' => $y1, 'tone' => 'accent', 'dash' => '6 3'];
            $this->shapes[] = ['t' => 'line', 'x1' => self::X0, 'y1' => $y2, 'x2' => self::X1, 'y2' => $y2, 'tone' => 'accent', 'dash' => '6 3'];
            $this->shapes[] = ['t' => 'text', 'x' => self::X0, 'y' => $y2 + 14, 's' => ucfirst($m['name']).' high / low', 'tone' => 'accent'];
            $k++;
        }
        if ($sess !== []) {
            $this->ext($b, $hi, 'accent');
            $this->ext($b, $lo, 'accent');
        }
        $this->levels[$id] = ['hi' => $hi, 'lo' => $lo];
        $this->num($n, ($a + $b) / 2, self::MID);
    }

    private function pair(string $id, float $a, float $b, int $n): void
    {
        $x = ($a + $b) / 2 - 12;
        $this->walk($x - 4);
        $this->shapes[] = ['t' => 'candle', 'x' => $x, 'o' => self::MID - 14, 'c' => self::MID + 12, 'h' => self::MID - 22, 'l' => self::MID + 22, 'tone' => 'dn'];
        $this->shapes[] = ['t' => 'candle', 'x' => $x + 16, 'o' => self::MID + 10, 'c' => self::MID - 10, 'h' => self::MID - 18, 'l' => self::MID + 24, 'tone' => 'up'];
        $this->ext($x - 6, self::MID - 22, 'accent');
        $this->ext($x - 6, self::MID + 24, 'accent');
        $this->levels[$id] = ['hi' => self::MID - 22, 'lo' => self::MID + 24];
        $this->x = $x + 24;
        $this->y = self::MID;
        $this->num($n, $x + 8, self::MID - 44);
    }

    private function trend(string $id, float $a, float $b, int $n): void
    {
        $from = self::MID + self::AMP * 0.6 * $this->sg;
        $to = self::MID - self::AMP * 0.5 * $this->sg;
        $pts = [];
        $k = 6;
        for ($j = 0; $j <= $k; $j++) {
            $x = $a + ($b - $a) * $j / $k;
            $pts[] = [$x, $from + ($to - $from) * $j / $k + ($j % 2 ? 10 : -10) * $this->sg];
        }
        $this->path($pts, 'ink2');
        $this->levels[$id] = ['hi' => min($from, $to) - 10, 'lo' => max($from, $to) + 10];
        [$this->x, $this->y] = end($pts);
        $this->shapes[] = ['t' => 'text', 'x' => $a, 'y' => min($from, $to) - 18, 's' => $this->sg === 1 ? 'higher highs and lows' : 'lower highs and lows', 'tone' => 'ink2'];
        $this->num($n, ($a + $b) / 2, (self::MID) + 30 * $this->sg);
    }

    private function pullback(string $id, float $a, float $b, int $n): void
    {
        $to = $this->y + 40 * $this->sg;
        $this->path([[$this->x, $this->y], [($a + $b) / 2, $to - 10 * $this->sg], [$b, $to]], 'ink2');
        $this->levels[$id] = ['hi' => min($this->y, $to), 'lo' => max($this->y, $to)];
        $this->x = $b;
        $this->y = $to;
        $this->num($n, ($a + $b) / 2, $to + 24 * $this->sg);
    }

    /** A close beyond the level in the trade's direction. */
    private function breakOf(float $lvl, float $a, float $b, int $n): void
    {
        $x = ($a + $b) / 2;
        $this->walk($x - 10, $lvl + 12 * $this->sg);
        $c = $lvl - 18 * $this->sg;
        $this->shapes[] = ['t' => 'candle', 'x' => $x - 6, 'o' => $lvl + 10 * $this->sg, 'c' => $c, 'h' => $c - 6 * $this->sg, 'l' => $lvl + 14 * $this->sg, 'tone' => $this->sg === 1 ? 'up' : 'dn'];
        $this->signal = ['x' => $x + 1, 'y' => $c, 'far' => $lvl + 14 * $this->sg];
        $this->x = $x + 8;
        $this->y = $c;
        $this->num($n, $x + 18, $c - 16 * $this->sg);
        $this->shapes[] = ['t' => 'text', 'x' => $x + 30, 'y' => $c - 12 * $this->sg, 's' => 'closes '.($this->sg === 1 ? 'above' : 'below'), 'tone' => 'ink'];
    }

    /** A poke past the level on the other side, closing back inside: the trade goes the other way. */
    private function sweep(float $lvl, float $a, float $b, int $n): void
    {
        $x = ($a + $b) / 2;
        $this->walk($x - 10, $lvl + 10 * $this->sg);
        $tip = $lvl + 26 * $this->sg;
        $o = $lvl - 4 * $this->sg;
        $c = $lvl - 10 * $this->sg;
        $this->shapes[] = ['t' => 'candle', 'x' => $x - 6, 'o' => $o + 16 * $this->sg, 'c' => $c, 'h' => $c - 4 * $this->sg, 'l' => $tip, 'tone' => $this->sg === 1 ? 'up' : 'dn'];
        $this->signal = ['x' => $x + 1, 'y' => $c, 'far' => $tip];
        $this->x = $x + 8;
        $this->y = $c;
        $this->num($n, $x + 18, $tip);
        $late = $x + 32 + 190 > self::X1;  // near the right edge: the words sit under the candle instead of running off
        $this->shapes[] = ['t' => 'text', 'x' => $late ? self::X1 : $x + 32, 'y' => $tip + ($late ? 38 * $this->sg : 4), 's' => 'pokes '.($this->sg === 1 ? 'below' : 'above').', closes back inside', 'tone' => 'ink'] + ($late ? ['anchor' => 'end'] : []);
    }

    private function ema(float $a, float $b, int $n, int $period, string $cond): void
    {
        $line = [];
        for ($x = self::X0; $x <= self::X1; $x += 30) {
            $line[] = [$x, self::MID + 18 * sin(($x - self::X0) / 140) + 10 * $this->sg];
        }
        $this->path($line, 'accent', 1.5);
        $this->shapes[] = ['t' => 'text', 'x' => self::X1 - 70, 'y' => end($line)[1] - 8, 's' => "EMA {$period}", 'tone' => 'accent'];
        $x = ($a + $b) / 2;
        $e = self::MID + 18 * sin(($x - self::X0) / 140) + 10 * $this->sg;
        $touch = str_starts_with($cond, 'touch');
        $c = $e - ($touch ? 8 : 16) * $this->sg;
        $this->walk($x - 10, $e - 30 * $this->sg);
        $this->shapes[] = ['t' => 'candle', 'x' => $x - 6, 'o' => $c + 4 * $this->sg, 'c' => $c, 'h' => $c - 6 * $this->sg, 'l' => $e + 4 * $this->sg, 'tone' => $this->sg === 1 ? 'up' : 'dn'];
        $this->signal = ['x' => $x + 1, 'y' => $c, 'far' => $e + 4 * $this->sg];
        $this->x = $x + 8;
        $this->y = $c;
        $this->num($n, $x + 18, $e + 22 * $this->sg);
        $this->shapes[] = ['t' => 'text', 'x' => $x + 32, 'y' => $e + 26 * $this->sg, 's' => $touch ? 'touches the EMA, closes on its side' : 'closes across the EMA', 'tone' => 'ink'];
    }

    private function fvg(string $id, float $a, float $b, int $n): void
    {
        $x = ($a + $b) / 2 - 16;
        $y = $this->y;
        $this->walk($x - 4);
        $up = $this->sg;
        $this->shapes[] = ['t' => 'candle', 'x' => $x, 'o' => $y, 'c' => $y - 8 * $up, 'h' => $y - 12 * $up, 'l' => $y + 4 * $up, 'tone' => $up === 1 ? 'up' : 'dn'];
        $this->shapes[] = ['t' => 'candle', 'x' => $x + 14, 'o' => $y - 8 * $up, 'c' => $y - 40 * $up, 'h' => $y - 44 * $up, 'l' => $y - 6 * $up, 'tone' => $up === 1 ? 'up' : 'dn'];
        $this->shapes[] = ['t' => 'candle', 'x' => $x + 28, 'o' => $y - 40 * $up, 'c' => $y - 48 * $up, 'h' => $y - 52 * $up, 'l' => $y - 26 * $up, 'tone' => $up === 1 ? 'up' : 'dn'];
        $g1 = $y - 12 * $up;
        $g2 = $y - 26 * $up;
        $this->shapes[] = ['t' => 'rect', 'x' => $x - 4, 'y' => min($g1, $g2), 'w' => 70, 'h' => abs($g1 - $g2), 'tone' => 'box'];
        $this->shapes[] = ['t' => 'text', 'x' => $x + 40, 'y' => min($g1, $g2) - 4, 's' => 'gap', 'tone' => 'accent'];
        $this->levels[$id] = ['hi' => min($g1, $g2), 'lo' => max($g1, $g2)];
        $this->signal = ['x' => $x + 35, 'y' => $y - 48 * $up, 'far' => $y + 4 * $up];
        $this->x = $x + 34;
        $this->y = $y - 48 * $up;
        $this->num($n, $x + 14, $y + 18 * $up);
    }

    private function shift(float $a, float $b, int $n): void
    {
        $u = $this->sg;
        $pts = [[$this->x, $this->y], [$a + 10, $this->y + 25 * $u], [$a + 30, $this->y + 5 * $u], [$a + 50, $this->y + 32 * $u], [$a + 70, $this->y - 10 * $u]];
        $this->path($pts, 'ink2');
        $this->ext2($a + 30, $this->y + 5 * $u, $a + 80, 'accent');
        $this->signal = ['x' => $a + 70, 'y' => $this->y - 10 * $u, 'far' => $this->y + 32 * $u];
        [$this->x, $this->y] = end($pts);
        $this->num($n, $a + 50, $this->y + 60 * $u);
        $this->shapes[] = ['t' => 'text', 'x' => $a + 76, 'y' => $this->y, 's' => 'breaks the last swing', 'tone' => 'ink'];
    }

    private function candleStep(float $a, float $b, int $n, string $pattern): void
    {
        $x = ($a + $b) / 2;
        $u = $this->sg;
        $y = $this->y;
        $this->walk($x - 10);
        $shape = match ($pattern) {
            'pin', 'hammer' => ['o' => $y - 4 * $u, 'c' => $y - 10 * $u, 'h' => $y - 14 * $u, 'l' => $y + 26 * $u],
            'doji' => ['o' => $y - 2 * $u, 'c' => $y - 4 * $u, 'h' => $y - 16 * $u, 'l' => $y + 14 * $u],
            'bald' => ['o' => $y + 6 * $u, 'c' => $y - 24 * $u, 'h' => $y - 24 * $u, 'l' => $y + 10 * $u],
            default => ['o' => $y + 6 * $u, 'c' => $y - 24 * $u, 'h' => $y - 28 * $u, 'l' => $y + 10 * $u],
        };
        if ($pattern === 'engulfing') {
            $this->shapes[] = ['t' => 'candle', 'x' => $x - 20, 'o' => $y - 8 * $u, 'c' => $y + 2 * $u, 'h' => $y - 12 * $u, 'l' => $y + 6 * $u, 'tone' => $u === 1 ? 'dn' : 'up'];
        }
        $this->shapes[] = ['t' => 'candle', 'x' => $x - 6] + $shape + ['tone' => $u === 1 ? 'up' : 'dn'];
        $this->signal = ['x' => $x + 1, 'y' => $shape['c'], 'far' => $shape['l']];
        $this->x = $x + 8;
        $this->y = $shape['c'];
        $this->num($n, $x + 18, $shape['l'] + 8 * $u);
        $this->shapes[] = ['t' => 'text', 'x' => $x + 30, 'y' => $shape['l'] + 12 * $u, 's' => ['pin' => 'pin bar', 'hammer' => 'hammer', 'doji' => 'doji', 'engulfing' => 'engulfing candle', 'strong' => 'strong candle', 'inside' => 'inside candle', 'bald' => 'bald candle'][$pattern] ?? 'candle closes the trade\'s way', 'tone' => 'ink'];
    }

    // ---- the trade ----------------------------------------------------------------------------------------------------

    private function trade(array $ir): void
    {
        $u = $this->sg;
        $en = $ir['entry']['params'] ?? [];
        $st = $ir['stop']['params'] ?? [];
        $tg = $ir['target']['params'] ?? [];
        $x = max($this->x, self::X0 + 40);
        $entry = $this->signal['y'] ?? $this->y;
        if (($en['type'] ?? 'close') !== 'close' && ($en['at'] ?? 'signal_candle') !== 'signal_candle') {
            $entry = $this->level((string) $en['at'], $x);
            $this->walk($x + 30, $entry);
            $x += 30;
        }
        $this->shapes[] = ['t' => 'dot', 'x' => $x, 'y' => $entry, 'tone' => 'accent'];
        $this->shapes[] = ['t' => 'text', 'x' => $x - 10, 'y' => $entry + 40 * $u, 's' => $u === 1 ? 'buy here' : 'sell here', 'tone' => 'accent', 'anchor' => 'end'];
        $stop = match ($st['at'] ?? 'signal_candle') {
            'level' => $this->level((string) ($st['level'] ?? ''), $x),
            'signal_candle' => ($this->signal['far'] ?? $entry + 25 * $u) + 4 * $u,
            default => $entry + 28 * $u,
        };
        $risk = abs($stop - $entry) ?: 25;
        $target = match ($tg['kind'] ?? 'r') {
            'level' => $this->level((string) ($tg['level'] ?? ''), $x, true),
            'r' => $entry - min(110, $risk * (float) ($tg['r'] ?? 2)) * $u,
            default => null,
        };
        $this->line($x, $stop, self::X1, $stop, 'stop', true);
        $this->shapes[] = ['t' => 'text', 'x' => self::X1 - 4, 'y' => $stop + ($u === 1 ? 14 : -6), 's' => 'stop', 'tone' => 'stop', 'anchor' => 'end'];
        $tLabel = ($tg['kind'] ?? 'r') === 'r' ? 'target '.rtrim(rtrim(number_format((float) ($tg['r'] ?? 2), 1), '0'), '.').' R' : 'target';
        if ($target === null) {
            $this->shapes[] = ['t' => 'text', 'x' => self::X1 - 4, 'y' => $entry - 30 * $u, 's' => 'no target: the stop or the time exit', 'tone' => 'ink2', 'anchor' => 'end'];
            $target = $entry - 60 * $u;
        } elseif ($target === -1.0) {
            $target = $entry - 70 * $u;
            $this->line($x, $target, self::X1, $target, 'miss', true);
            $this->shapes[] = ['t' => 'text', 'x' => self::X1 - 4, 'y' => $target - 6, 's' => 'target ?', 'tone' => 'miss', 'anchor' => 'end'];
        } else {
            $this->line($x, $target, self::X1, $target, 'go', false);
            $this->shapes[] = ['t' => 'text', 'x' => self::X1 - 4, 'y' => $target - 6, 's' => $tLabel, 'tone' => 'go', 'anchor' => 'end'];
        }
        $this->path([[$x, $entry], [$x + 40, $entry + 8 * $u], [$x + 80, ($entry + $target) / 2], [$x + 120, ($entry + $target) / 2 + 6 * $u], [min(self::X1 - 60, $x + 150), $target]], 'ink2');
    }

    // ---- helpers ------------------------------------------------------------------------------------------------------

    /**
     * A ref's sketch y: a step's high / low / far / near, or a red dashed stand-in where the step is missing.
     * With $quiet the stand-in is not drawn and -1 is returned (the caller draws its own "?").
     */
    private function level(string $ref, float $x, bool $quiet = false): float
    {
        [$id, $out] = array_pad(explode('.', $ref, 2), 2, null);
        if (! isset($this->levels[$id]) && str_starts_with($id, 'lvl:') && LevelRegistry::parse($id) !== null) {
            // a global level: drawn as a named band before the step that uses it (SB-4 P1)
            $hi = self::MID - self::AMP * 0.55;
            $lo = self::MID + self::AMP * 0.55;
            $a = max(self::X0, $x - 150);
            $this->shapes[] = ['t' => 'line', 'x1' => $a, 'y1' => $hi, 'x2' => self::X1, 'y2' => $hi, 'tone' => 'accent', 'dash' => '6 3'];
            $this->shapes[] = ['t' => 'line', 'x1' => $a, 'y1' => $lo, 'x2' => self::X1, 'y2' => $lo, 'tone' => 'accent', 'dash' => '6 3'];
            $name = ucfirst(substr(LevelRegistry::words($id), 4));
            $this->shapes[] = ['t' => 'text', 'x' => $a, 'y' => $hi - 6, 's' => $name.' high', 'tone' => 'accent'];
            $this->shapes[] = ['t' => 'text', 'x' => $a, 'y' => $lo + 15, 's' => $name.' low', 'tone' => 'accent'];
            $this->levels[$id] = ['hi' => $hi, 'lo' => $lo];
        }
        if (! isset($this->levels[$id])) {
            $this->missing = true;
            if ($quiet) {
                return -1.0;
            }
            $hi = self::MID - self::AMP * 0.55;
            $lo = self::MID + self::AMP * 0.55;
            if (! in_array($id, $this->ids, true) && ! isset($this->levels['?'.$id])) {
                $a = max(self::X0, $x - 120);
                $this->shapes[] = ['t' => 'rect', 'x' => $a, 'y' => $hi, 'w' => 90, 'h' => $lo - $hi, 'tone' => 'miss'];
                $this->shapes[] = ['t' => 'text', 'x' => $a + 4, 'y' => $hi - 6, 's' => 'missing “'.($id ?: '?').'”', 'tone' => 'miss'];
                $this->levels['?'.$id] = ['hi' => $hi, 'lo' => $lo];
            }
            $l = ['hi' => $hi, 'lo' => $lo];
        } else {
            $l = $this->levels[$id];
        }

        return match ($out) {
            'high' => $l['hi'],
            'low' => $l['lo'],
            'mid' => ($l['hi'] + $l['lo']) / 2,
            'far' => $this->sg === 1 ? $l['hi'] : $l['lo'],
            'near' => $this->sg === 1 ? $l['lo'] : $l['hi'],
            default => $this->sg === 1 ? $l['hi'] : $l['lo'],
        };
    }

    /** A sweep of a whole range pokes the side opposite the trade: below the low for a buy, above the high for a sell. */
    private function sweptSide(string $ref): string
    {
        return $ref === '' || str_contains($ref, '.') ? $ref : $ref.($this->sg === 1 ? '.low' : '.high');
    }

    /** Buy or sell for the sketch: the rule's side, else what its first level step implies. */
    private function side(array $ir): int
    {
        if (($ir['side'] ?? 'both') !== 'both') {
            return $ir['side'] === 'short' ? -1 : 1;
        }
        foreach ($ir['setup'] ?? [] as $s) {
            $lvl = (string) ($s['params']['level'] ?? '');
            if ($s['block'] === 'sweep' && str_ends_with($lvl, '.high')) {
                return -1;
            }
            if ($s['block'] === 'break' && str_ends_with($lvl, '.low')) {
                return -1;
            }
        }

        return 1;
    }

    private function walk(float $toX, ?float $toY = null): void
    {
        if ($toX <= $this->x + 2) {
            return;
        }
        $toY ??= $this->y;
        $mid = ($this->x + $toX) / 2;
        $this->path([[$this->x, $this->y], [$mid, ($this->y + $toY) / 2 + 8], [$toX, $toY]], 'ink2');
        $this->x = $toX;
        $this->y = $toY;
    }

    private function zigzag(float $a, float $b, float $top, float $bot, int $k): void
    {
        $pts = [[$this->x, $this->y]];
        for ($j = 0; $j <= $k; $j++) {
            $pts[] = [$a + ($b - $a) * $j / $k, $j % 2 ? $top : $bot];
        }
        $this->path($pts, 'ink2');
        [$this->x, $this->y] = end($pts);
    }

    private function ext(float $from, float $y, string $tone): void
    {
        $this->shapes[] = ['t' => 'line', 'x1' => $from, 'y1' => $y, 'x2' => self::X1, 'y2' => $y, 'tone' => $tone, 'dash' => '2 4'];
    }

    private function ext2(float $from, float $y, float $to, string $tone): void
    {
        $this->shapes[] = ['t' => 'line', 'x1' => $from, 'y1' => $y, 'x2' => $to, 'y2' => $y, 'tone' => $tone, 'dash' => '2 4'];
    }

    private function line(float $x1, float $y1, float $x2, float $y2, string $tone, bool $dash): void
    {
        $this->shapes[] = ['t' => 'line', 'x1' => $x1, 'y1' => $y1, 'x2' => $x2, 'y2' => $y2, 'tone' => $tone, 'dash' => $dash ? '5 4' : null, 'wide' => true];
    }

    private function path(array $pts, string $tone, float $w = 2): void
    {
        $this->shapes[] = ['t' => 'path', 'd' => 'M'.implode(' L', array_map(fn ($p) => round($p[0], 1).' '.round($p[1], 1), $pts)), 'tone' => $tone, 'w' => $w];
    }

    private function num(int $n, float $x, float $y): void
    {
        $this->shapes[] = ['t' => 'num', 'x' => $x, 'y' => max(20, min(self::H - 40, $y)), 's' => (string) $n, 'tone' => 'accent'];
    }

    private function axis(array $ir, array $slots): void
    {
        $tz = (string) ($ir['tz'] ?? 'UTC');
        $this->shapes[] = ['t' => 'line', 'x1' => self::X0, 'y1' => self::H - 40, 'x2' => self::X1, 'y2' => self::H - 40, 'tone' => 'rule', 'dash' => null];
        $lastX = -100.0;
        $ticks = [];
        foreach ($ir['setup'] ?? [] as $i => $s) {
            if (isset($s['window']['from'])) {
                $ticks[] = [$slots[$i][0], $s['window']['from']];
                if (($s['block'] ?? '') === 'marks') {  // the marked sessions end here: the next step starts no earlier
                    $ticks[] = [$slots[$i][1], $s['window']['to']];
                }
            }
        }
        foreach ($ticks as [$x, $hm]) {
            if ($x - $lastX >= 64) {
                $this->shapes[] = ['t' => 'text', 'x' => $x, 'y' => self::H - 24, 's' => $hm, 'tone' => 'ink2'];
                $ist = trim(SessionCatalog::inIst($hm, null, $tz), ' ()');  // owner 17 Dec 2026: IST beside every time
                if ($ist !== '') {
                    $this->shapes[] = ['t' => 'text', 'x' => $x, 'y' => self::H - 8, 's' => $ist, 'tone' => 'ink2'];
                }
                $lastX = $x;
            }
        }
        $zone = str_replace('_', ' ', substr((string) strrchr('/'.$tz, '/'), 1));
        $this->shapes[] = ['t' => 'text', 'x' => self::X1, 'y' => self::H - 24, 's' => strtoupper((string) ($ir['market'] ?? '')).' · '.strtoupper((string) ($ir['tf'] ?? '')).' · times '.$zone, 'tone' => 'ink2', 'anchor' => 'end'];
    }

    private function min(string $hhmm): int
    {
        [$h, $m] = array_map('intval', explode(':', $hhmm.':0'));

        return $h * 60 + $m;
    }
}
