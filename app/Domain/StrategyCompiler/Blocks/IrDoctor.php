<?php

namespace App\Domain\StrategyCompiler\Blocks;

/**
 * The builder's checks in plain words, each with the setting it is about and, where a program can do it safely, a
 * fix (owner 17 Dec 2026: "those must be clickable and must help to fix if possible"). Reads IrValidator's messages;
 * never decides a number the video did not give except a window it says it chose.
 *
 * A diagnosis: ['text' => plain sentence, 'field' => element id in the builder or null,
 *               'fix' => ['label' => what it will do, 'ops' => list of edits] or null].
 */
class IrDoctor
{
    /** Block names an AI draft may use for a step it forgot, by what the missing name says. */
    private const GUESS = ['box' => 'box', 'range' => 'box', 'asia' => 'box', 'globex' => 'box', 'trend' => 'trend',
        'pullback' => 'pullback', 'fvg' => 'fvg', 'gap' => 'fvg', 'sweep' => 'sweep', 'break' => 'break', 'ema' => 'ema'];

    /** What a start's numbers are called on the card. */
    private const NUMBERS = ['ema' => ['period' => "The EMA's number of candles"], 'rsi' => ['period' => "The RSI's number of candles", 'level' => 'The RSI level'],
        'ema_cross' => ['fast' => 'The fast EMA', 'slow' => 'The slow EMA'],
        'macd_cross' => ['fast' => "MACD's first number (fast)", 'slow' => "MACD's second number (slow)", 'signal' => "MACD's third number (signal)"],
        'supertrend_flip' => ['period' => "Supertrend's number of candles", 'mult' => "Supertrend's ATR ×"],
        'bands_break' => ['period' => "The Bollinger bands' number of candles", 'std' => "The Bollinger bands' width"]];

    public function __construct(private readonly Vocabulary $vocabulary) {}

    /**
     * @param  list<string>  $errors  IrValidator's messages for this rule
     * @return list<array{text: string, field: ?string, fix: ?array}>
     */
    /**
     * An AI draft's settings it never mentioned (28 Dec 2026, draft 83: an order block zone without "touches", a setting
     * only support / resistance zones use): every required setting the vocabulary gives a default for is filled with it,
     * in the steps, the only-if boxes and the trade parts. A person's builder asks instead (its own empty-setting path).
     */
    public function defaults(array $ir): array
    {
        $fill = function (array $b): array {
            $def = $this->vocabulary->block((string) ($b['block'] ?? ''));
            if ($def === null) {
                return $b;
            }
            foreach ($def['params'] ?? [] as $p => $s) {
                if (($s['required'] ?? false) && array_key_exists('default', $s) && ! array_key_exists($p, $b['params'] ?? [])) {
                    $b['params'][$p] = $s['default'];
                }
            }

            return $b;
        };
        foreach (['setup'] as $part) {
            $ir[$part] = array_map(fn ($b) => is_array($b) ? $fill($b) : $b, $ir[$part] ?? []);
        }
        foreach ($ir['ways'] ?? [] as $k => $w) {
            $ir['ways'][$k]['all'] = array_map(fn ($b) => is_array($b) ? $fill($b) : $b, $w['all'] ?? []);
        }
        foreach (['entry', 'stop', 'target'] as $part) {
            if (is_array($ir[$part] ?? null)) {
                $ir[$part] = $fill($ir[$part]);
            }
        }

        return $ir;
    }

    public function diagnose(array $ir, array $errors): array
    {
        $out = [];
        foreach ($errors as $e) {
            [$at, $msg] = array_pad(explode(': ', $e, 2), 2, '');
            $out[] = $this->one($ir, $at, $msg);
        }

        return $out;
    }

    /** The rule with one fix's edits made. */
    public function apply(array $ir, array $fix): array
    {
        foreach ($fix['ops'] ?? [] as $op) {
            $ir = match ($op['op']) {
                'insert' => $this->insert($ir, (int) $op['at'], $op['step']),
                'move' => $this->move($ir, (int) $op['from'], (int) $op['to']),
                'set' => $this->set($ir, (string) $op['path'], $op['value']),
                default => $ir,
            };
        }

        return $ir;
    }

    private function one(array $ir, string $at, string $msg): array
    {
        $where = $this->where($ir, $at);
        $field = $this->field($at);
        if (preg_match('/^(setup\[(\d+)\]|entry|stop|target|manage\[\d+\]|exit\[\d+\])\.params\.(\w+)$/', $at, $m)
            && str_starts_with($msg, 'must name an earlier step')) {
            return $this->badRef($ir, $at, $m[2] !== '' ? (int) $m[2] : null, $where, $field, $msg);
        }
        if (str_starts_with($msg, 'the market is closed at ') && ($h = \App\Domain\MarketData\Sessions\SessionCatalog::clockHours($ir['market'] ?? null)) !== null) {
            $start = str_starts_with($at, 'setup');
            $shift = fn (string $t, int $min) => sprintf('%02d:%02d', intdiv($this->minutes($t) + $min, 60), ($this->minutes($t) + $min) % 60);
            $to = $start ? $shift($h['open'], 5) : $shift($h['close'], -15);

            return ['text' => ucfirst($msg).' IST, so the trade would never '.($start ? 'start' : 'close then').". It trades from {$h['open']} to {$h['close']} IST.",
                'field' => $start ? 'st-time' : 'ex-time', 'fix' => ['label' => ($start ? 'Start' : 'Close').' at '.$to,
                    'ops' => [['op' => 'set', 'path' => str_replace(['[', ']'], ['.', ''], $at).($start ? '.from' : ''), 'value' => $to]]]];
        }
        if (preg_match('/^setup\[(\d+)\]\.window$/', $at, $m) && str_starts_with($msg, 'must end after it starts') && ($s = $this->overnight($ir, (int) $m[1])) !== null) {
            $w = $ir['setup'][(int) $m[1]]['window'];

            return ['text' => "{$where} runs past midnight ({$w['from']}–{$w['to']}); a window must end the day it starts. It matches the {$s['name']}.",
                'field' => "f-ws-{$m[1]}", 'fix' => ['label' => "Use the {$s['name']} from the session list",
                    'ops' => [['op' => 'set', 'path' => "setup.{$m[1]}.window", 'value' => ['session' => $s['id']]]]]];
        }
        $clock = preg_match('/^setup\[(\d+)\]\.window$/', $at, $m) && ($ir['setup'][(int) $m[1]]['block'] ?? null) === 'at_time' && ! isset($ir['setup'][(int) $m[1]]['window']['session']);
        if ($clock || preg_match('/^exit\[\d+\]\.params\.at$/', $at)) {
            return ['text' => $clock ? 'Pick the time the trade starts.' : 'Pick the time the trade closes.', 'field' => $clock ? 'st-time' : 'ex-time', 'fix' => null];
        }
        if (preg_match('/^setup\[(\d+)\]\.window(\.minutes)?$/', $at, $m) && str_contains($msg, 'session')) {
            return ['text' => "{$where} names a session that is not in the session list for this market. Pick one from the list (add a missing one to the global list first).",
                'field' => "f-ws-{$m[1]}", 'fix' => null];
        }
        if (preg_match('/^setup\[(\d+)\]\.params\.(\w+)$/', $at, $m) && ($number = $this->number($ir, (int) $m[1], $m[2], $field)) !== null) {
            return $number;
        }
        if ($at === 'direction_from') {
            $pick = $this->lastWithDirection($ir);

            return ['text' => 'No step decides buy or sell yet.', 'field' => 'f-dir',
                'fix' => $pick === null ? null : ['label' => 'Let step '.($pick + 1).' ('.$this->label($ir['setup'][$pick]['block']).') decide buy or sell',
                    'ops' => [['op' => 'set', 'path' => 'direction_from', 'value' => $ir['setup'][$pick]['id']]]]];
        }
        if (preg_match('/^setup\[(\d+)\]$/', $at, $m) && str_contains($msg, 'window')) {
            $i = (int) $m[1];

            return ['text' => "{$where} needs the times it looks between.", 'field' => "f-wf-{$i}",
                'fix' => ['label' => "Look between 08:00 and 09:00 (change the times after)",
                    'ops' => [['op' => 'set', 'path' => "setup.{$i}.window", 'value' => ['from' => '08:00', 'to' => '09:00']]]]];
        }
        if (($ask = $this->ask($ir, $at)) !== null) {
            return ['text' => "{$where}: {$ask}.", 'field' => $field, 'fix' => null];
        }
        if (preg_match('/\.params\.(\w+)$/', $at, $m) && str_starts_with($msg, 'is required')) {
            return ['text' => "{$where}: fill in “".str_replace('_', ' ', $m[1]).'”.', 'field' => $field, 'fix' => null];
        }
        if (str_ends_with($at, '.params.at') && str_contains($msg, 'makes a candle')) {
            $atr = $this->vocabulary->block('stop')['params']['atr_mult']['default'] ?? null;

            return ['text' => "{$where} is set to “the other end of the signal candle”, but this start has no signal candle (a start at a time has none). Pick another stop, such as ATR from entry.",
                'field' => $field, 'fix' => $atr === null || ! str_starts_with($at, 'stop') ? null : ['label' => "Use a stop {$atr} ATR from entry",
                    'ops' => [['op' => 'set', 'path' => 'stop.params', 'value' => ['at' => 'atr', 'atr_mult' => $atr, 'offset_pts' => 0]]]]];
        }

        return ['text' => "{$where}: {$msg}.", 'field' => $field, 'fix' => null];
    }

    /**
     * A clock window past midnight (28 Dec 2026, draft 85: "19:00–03:00" for the Asian range): the catalog session of the
     * rule's market that covers most of it today, when it covers at least 60 % (THUMB RULE: sessions from the catalog).
     */
    private function overnight(array $ir, int $i): ?array
    {
        $w = $ir['setup'][$i]['window'] ?? [];
        if (! isset($w['from'], $w['to'])) {
            return null;
        }
        $tz = (string) ($ir['tz'] ?? 'UTC');
        $span = function (string $a, string $b): array {
            $f = $this->minutes($a);
            $t = $this->minutes($b);

            return [$f, $t + ($t <= $f ? 1440 : 0)];
        };
        [$f, $t] = $span($w['from'], $w['to']);
        $best = null;
        foreach (\App\Domain\MarketData\Sessions\SessionCatalog::namedWindows($ir['market'] ?? null) as $s) {
            $c = \App\Domain\MarketData\Sessions\SessionCatalog::clock(['session' => $s['id']], $tz);
            if ($c === null) {
                continue;
            }
            [$a, $b] = $span($c['from'], $c['to']);
            $share = max(0, min($t, $b) - max($f, $a)) / max(1, max($t, $b) - min($f, $a));  // overlap over the union
            if ($share >= 0.6 && ($best === null || $share > $best[0])) {
                $best = [$share, $s];
            }
        }

        return $best[1] ?? null;
    }

    /** A number of a start that cannot be used, said with its limits and a one-tap number that works (owner's test 25 Dec 2026). */
    private function number(array $ir, int $i, string $key, ?string $field): ?array
    {
        $step = $ir['setup'][$i] ?? [];
        $spec = $this->vocabulary->block((string) ($step['block'] ?? ''))['params'][$key] ?? [];
        if (! in_array($spec['type'] ?? null, ['int', 'number'], true) || ! isset($spec['min'], $spec['max'])) {
            return null;
        }
        $v = $step['params'][$key] ?? null;
        $slow = $step['params']['slow'] ?? null;
        $set = fn (string $k, int|float $to) => ['op' => 'set', 'path' => "setup.{$i}.params.{$k}", 'value' => $to];
        $name = self::NUMBERS[$step['block']][$key] ?? $this->label($step['block']).' '.str_replace('_', ' ', $key);
        if ($key === 'fast' && is_int($v) && is_int($slow) && $v >= $slow && $v >= $spec['min'] && $v <= $spec['max']) {
            $all = $this->vocabulary->block($step['block'])['params'];
            [$a, $b] = $v > $slow && $slow >= $spec['min'] ? [$slow, $v] : [$all['fast']['default'], $all['slow']['default']];

            return ['text' => "{$name} must be the smaller number: {$v} is not under {$slow}.", 'field' => $field,
                'fix' => ['label' => "Use {$a} and {$b}", 'ops' => [$set('fast', $a), $set('slow', $b)]]];
        }
        $int = $spec['type'] === 'int';
        $to = is_numeric($v) && ! in_array($key, ['fast', 'slow'], true) ? max($spec['min'], min($spec['max'], $int ? (int) round((float) $v) : (float) $v)) : ($spec['default'] ?? 20);

        return ['text' => isset($spec['ask']) ? 'Step '.($i + 1).' ('.$this->label($step['block'])."): {$spec['ask']}."
            : "{$name} must be a ".($int ? 'whole ' : '')."number from {$spec['min']} to {$spec['max']}.", 'field' => $field,
            'fix' => ['label' => "Use {$to}", 'ops' => [$set($key, $to)]]];
    }

    private function badRef(array $ir, string $at, ?int $i, string $where, ?string $field, string $msg): array
    {
        $path = str_replace(['[', ']'], ['.', ''], $at);
        $value = (string) (data_get($ir, $path) ?? '');
        [$id, $out] = array_pad(explode('.', $value, 2), 2, null);
        $ids = array_column($ir['setup'], 'id');
        $j = array_search($id, $ids, true);
        $before = $i ?? count($ir['setup']);
        $what = $value === '' ? 'nothing yet' : "“{$value}”";
        if (str_starts_with($value, 'lvl:')) {
            return ['text' => "{$where} names a level that is not in the global level list for this market. Pick one from the list (Level · …).", 'field' => $field, 'fix' => null];
        }
        if ($j !== false && $j >= $before) {
            return ['text' => "{$where} points at step ".($j + 1).', which comes after it. A step can only use steps above it.', 'field' => $field,
                'fix' => ['label' => 'Move step '.($j + 1).' ('.$this->label($ir['setup'][$j]['block']).') up, before '.strtolower($where),
                    'ops' => [['op' => 'move', 'from' => $j, 'to' => $before]]]];
        }
        if ($j === false && $id !== null && $id !== '' && ($block = $this->guess($id, $msg)) !== null) {
            $first = $this->firstUse($ir, $id) ?? $before;
            [$step, $ops, $words] = $this->newStep($ir, $id, $block, $first);

            return ['text' => "{$where} points at {$what}, but there is no ".$this->label($block).' step called “'.$id.'” above it.', 'field' => $field,
                'fix' => ['label' => 'Add a '.$this->label($block).' step'.$words, 'ops' => [['op' => 'insert', 'at' => $first, 'step' => $step], ...$ops]]];
        }

        return ['text' => "{$where} points at {$what}. Pick an earlier step from the list".(str_contains($msg, 'high and low') ? ' that has a high and a low (a Box, Trend or Candle pair)' : '').'.', 'field' => $field, 'fix' => null];
    }

    /** A step for a missing name: a window step takes the window of the step that uses it, which then looks after it. */
    private function newStep(array $ir, string $id, string $block, int $first): array
    {
        $def = $this->vocabulary->block($block);
        $user = $ir['setup'][$first] ?? null;
        $tf = $user['params']['tf'] ?? $ir['tf'] ?? null;
        $step = ['id' => $id, 'block' => $block, 'params' => isset($def['params']['tf']) && $tf ? ['tf' => $tf] : []];
        $ops = [];
        $words = '';
        if (($def['needs_window'] ?? false) || $def['kind'] === 'window') {
            $w = $user['window'] ?? ['from' => '08:00', 'to' => '09:00'];
            $step['window'] = $w;
            if (isset($w['session'])) {  // a named session: the new step takes it, the step after looks on for 4 hours
                $words = ' for '.(\App\Domain\MarketData\Sessions\SessionCatalog::namedWindow((string) $w['session'])['name'] ?? $w['session']).' as step '.($first + 1);
                $bars = max(1, intdiv(240, ['1m' => 1, '3m' => 3, '5m' => 5, '15m' => 15, '30m' => 30, '1h' => 60, '4h' => 240][$tf] ?? 1));
                $ops[] = ['op' => 'set', 'path' => 'setup.'.($first + 1), 'value' => array_diff_key($user, ['window' => 1]) + ['within_bars' => $bars]];

                return [$step, $ops, $words.'; the '.$this->label($user['block']).' then looks for the 4 hours after it'];
            }
            $words = " for {$w['from']}–{$w['to']}".\App\Domain\MarketData\Sessions\SessionCatalog::inIst($w['from'], $w['to'], (string) ($ir['tz'] ?? 'UTC'));
            if (isset($user['window'])) {
                $end = min(23 * 60 + 59, $this->minutes($w['to']) + 4 * 60);
                $to = sprintf('%02d:%02d', intdiv($end, 60), $end % 60);
                $ops[] = ['op' => 'set', 'path' => 'setup.'.($first + 1).'.window', 'value' => ['from' => $w['to'], 'to' => $to]];
                $words .= ' as step '.($first + 1).'; the '.$this->label($user['block']).' then looks from '.$w['to'].' to '.$to;
            } else {
                $words .= ' as step '.($first + 1);
            }
        }

        return [$step, $ops, $words];
    }

    private function guess(string $id, string $msg): ?string
    {
        foreach (self::GUESS as $word => $block) {
            if (str_contains(strtolower($id), $word)) {
                return $block;
            }
        }

        return str_contains($msg, 'high and low') ? 'box' : null;
    }

    private function firstUse(array $ir, string $id): ?int
    {
        foreach ($ir['setup'] as $i => $s) {
            foreach ($s['params'] ?? [] as $v) {
                if (is_string($v) && ($v === $id || str_starts_with($v, $id.'.'))) {
                    return $i;
                }
            }
        }

        return null;
    }

    private function lastWithDirection(array $ir): ?int
    {
        $pick = null;
        foreach ($ir['setup'] as $i => $s) {
            if (in_array('direction', $this->vocabulary->block($s['block'])['outputs'] ?? [], true)) {
                $pick = $i;
            }
        }

        return $pick;
    }

    /** What to do about a setting, in the vocabulary's own words ("ask"), whatever is wrong with it; null when it has none. */
    private function ask(array $ir, string $at): ?string
    {
        if (! preg_match('/^((?:setup|ways)\[.+\]|entry|stop|target)\.params\.(\w+)$/', $at, $m)) {
            return null;
        }
        $block = (string) data_get($ir, str_replace(['[', ']'], ['.', ''], $m[1]).'.block');

        return $this->vocabulary->block($block)['params'][$m[2]]['ask'] ?? null;
    }

    private function where(array $ir, string $at): string
    {
        if (preg_match('/^ways\[(\d+)\]\.all\[(\d+)\]/', $at, $m)) {
            $b = data_get($ir, "ways.{$m[1]}.all.{$m[2]}.block");

            return 'A check'.(is_string($b) ? ' ('.$this->label($b).')' : '');
        }
        if (preg_match('/^setup\[(\d+)\]/', $at, $m)) {
            $s = $ir['setup'][(int) $m[1]] ?? null;

            return 'Step '.($m[1] + 1).($s ? ' ('.$this->label($s['block']).')' : '');
        }
        if (preg_match('/^(manage|exit)\[(\d+)\]/', $at, $m)) {
            return ucfirst($m[1]).' '.($m[2] + 1);
        }
        $part = explode('.', $at)[0];

        return ['entry' => 'The entry', 'stop' => 'The stop', 'target' => 'The target', 'direction_from' => 'Buy or sell'][$part] ?? ucfirst(str_replace('_', ' ', $part));
    }

    /** The builder's element id for a setting (resources/views/livewire/admin/partials/builder-param.blade.php). */
    private function field(string $at): ?string
    {
        if (preg_match('/^setup\[(\d+)\]\.window/', $at, $m) || preg_match('/^setup\[(\d+)\]$/', $at, $m)) {
            return "f-wf-{$m[1]}";
        }
        if (preg_match('/^(setup|manage|exit)\[(\d+)\]\.params\.(\w+)$/', $at, $m)) {
            return 'f-ir-'.$m[1].'-'.$m[2].'-params-'.str_replace('_', '-', $m[3]);
        }
        if (preg_match('/^(entry|stop|target)\.params\.(\w+)$/', $at, $m)) {
            return 'f-ir-'.$m[1].'-params-'.str_replace('_', '-', $m[2]);
        }

        return ['direction_from' => 'f-dir', 'name' => 'f-name', 'market' => 'f-market', 'tf' => 'f-tf', 'tz' => 'f-tz', 'max_trades_per_day' => 'f-max'][$at] ?? null;
    }

    private function label(string $block): string
    {
        return $this->vocabulary->block($block)['label'] ?? ucfirst($block);
    }

    private function minutes(string $hhmm): int
    {
        [$h, $m] = array_map('intval', explode(':', $hhmm));

        return $h * 60 + $m;
    }

    private function insert(array $ir, int $at, array $step): array
    {
        if (in_array($step['id'], array_column($ir['setup'], 'id'), true)) {
            return $ir;
        }
        array_splice($ir['setup'], max(0, min($at, count($ir['setup']))), 0, [$step]);

        return $ir;
    }

    private function move(array $ir, int $from, int $to): array
    {
        if (! isset($ir['setup'][$from]) || $to >= $from) {
            return $ir;
        }
        $step = array_splice($ir['setup'], $from, 1)[0];
        array_splice($ir['setup'], $to, 0, [$step]);

        return $ir;
    }

    private function set(array $ir, string $path, mixed $value): array
    {
        data_set($ir, $path, $value);

        return $ir;
    }
}
