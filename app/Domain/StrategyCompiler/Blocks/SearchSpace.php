<?php

namespace App\Domain\StrategyCompiler\Blocks;

use App\Domain\MarketData\Sessions\SessionCatalog;

/**
 * What "Find a better version" may change on one rule with option legs (mockup 129, owner 26 Dec 2026): each setting of
 * config/strategy_search.json as values for this rule, every value with the edits (`ops`) that put it in. Settings
 * write to different places, so any mix of values is a rule; pairs the blocks refuse are listed by clashes(). Sentinel
 * publiclab/search.py makes the same edits (cross-language test on contracts/samples/strategy_search_ops.json).
 */
final class SearchSpace
{
    private static ?array $file = null;

    public function __construct(private readonly IrValidator $validator)
    {
    }

    public static function config(): array
    {
        return self::$file ??= json_decode((string) file_get_contents(base_path('config/strategy_search.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    /** How many tests a search on this rule makes; one whose trades stay open for weeks makes fewer, slower ones. */
    public static function rounds(array $ir): array
    {
        return array_replace(self::config()['rounds'], OpenFor::long($ir) ? array_intersect_key(self::config()['held'], ['mix' => 1, 'near' => 1]) : []);
    }

    /**
     * @return list<array{id: string, name: string, long: string, group: string, now: string, at: ?int, values: list<array{label: string, ops: list<array<string, mixed>>}>}>
     *         now = the rule's own value in words, at = its place in the values (null: it is not one of them)
     */
    public function of(array $ir): array
    {
        if (OptionCatalog::tradesChart($ir['position'] ?? null)) {
            return $this->chart(RuleChanges::normal($ir));
        }
        $ir = RuleChanges::normal($ir);
        $out = [];
        $held = OpenFor::long($ir);
        foreach (self::config()['settings'] as $s) {
            if (($s['held'] ?? false) && ! $held) {
                continue;
            }
            $s['pct'] = $held ? $s['pct_held'] ?? $s['pct'] ?? null : $s['pct'] ?? null;
            $got = match ($s['id']) {
                'start' => $this->start($ir, $s),
                'close' => $this->close($ir, $s),
                'profit', 'loss' => $this->money($ir, $s),
                'leg' => $this->legStop($ir, $s),
                'again' => $this->again($ir, $s),
                'premium' => $this->premium($ir, $s),
                'leave' => $this->leave($ir, $s),
                'target' => $this->legTarget($ir, $s),
                'lock' => $this->lock($ir, $s),
                'strike' => $this->strikes($ir, $s),
                'hedge' => $this->hedge($ir, $s),
                'skip' => $this->skip($ir, $s),
            };
            if ($got === null) {
                continue;
            }
            [$now, $values] = $got;
            $values = array_values(array_filter($values, fn ($v) => $v['label'] === $now || $this->validator->validate(self::apply($ir, $v['ops'])) === []));
            if (count($values) > 1) {
                $at = array_search($now, array_column($values, 'label'), true);
                $out[] = ['id' => $s['id'], 'name' => $s['name'], 'long' => $s['long'], 'group' => $s['group'], 'now' => $now, 'at' => $at === false ? null : $at, 'values' => $values];
            }
        }

        return $out;
    }

    /**
     * A chart rule's settings (30 Dec 2026, owner: "Find better version is not ready" for video rules), made from the
     * rule's own blocks only: its target in R, its stop, each of its checks (on / off and its own choices), and the entry
     * on a smaller timeframe. A block the rule does not use is never tried; the start's kind is never swapped. Values
     * from config/strategy_search.json › chart; a value the rule checker refuses is left out.
     *
     * @return list<array<string, mixed>>
     */
    private function chart(array $ir): array
    {
        $c = self::config()['chart'];
        $num = fn ($v) => rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');
        $raw = [];
        $tg = $ir['target']['params'] ?? [];
        if (($tg['kind'] ?? null) === 'r') {
            $now = $num($tg['r']).' R';
            $raw[] = ['id' => 'target_r', 'name' => 'Target', 'long' => 'Target in R', 'group' => 'settings', 'now' => $now,
                'values' => array_map(fn ($r) => ['label' => $num($r).' R', 'ops' => [['at' => ['target', 'params', 'r'], 'set' => (float) $r]]], $c['target_r'])];
        }
        $st = $ir['stop']['params'] ?? [];
        $stopWords = ['signal_candle' => 'the signal candle', 'swing' => 'the last swing', 'atr' => $num($c['atr_mult']).' ATR'];
        if (isset($stopWords[$st['at'] ?? ''])) {
            $raw[] = ['id' => 'stop_at', 'name' => 'Stop', 'long' => 'Stop at', 'group' => 'settings', 'choice' => true, 'now' => $stopWords[$st['at']],
                'values' => array_map(fn ($a) => ['label' => $stopWords[$a], 'ops' => [['at' => ['stop', 'params'], 'set' => ['at' => $a, 'offset_pts' => 0] + ($a === 'atr' ? ['atr_mult' => (float) ($st['atr_mult'] ?? $c['atr_mult'])] : [])]]], $c['stops'])];
        }
        foreach ($ir['ways'] ?? [] as $w => $box) {
            $alone = count($box['all'] ?? []) === 1;
            foreach ($box['all'] ?? [] as $b) {
                $name = $this->blockLabel($b['block']);
                $off = $alone ? ['at' => ['ways'], 'set' => array_values(array_filter($ir['ways'], fn ($x, $i) => $i !== $w, ARRAY_FILTER_USE_BOTH))]
                    : ['at' => ['ways', $w, 'all'], 'by' => 'block', 'id' => $b['block'], 'set' => null];
                $with = fn (array $p) => ['at' => ['ways', $w, 'all'], 'by' => 'block', 'id' => $b['block'], 'set' => ['block' => $b['block'], 'params' => array_replace($b['params'] ?? [], $p)]];
                $vals = [['label' => 'as in the rule', 'ops' => []], ['label' => 'off', 'ops' => [$off]]];
                if ($b['block'] === 'bias_side') {
                    foreach ($c['bias'] as $p) {
                        $vals[] = ['label' => ($p['mode'] === 'with' ? 'with' : 'not against').', '.($p['frames'] === 'usual' ? 'usual four' : 'above the chart'), 'ops' => [$with($p)]];
                    }
                } elseif ($b['block'] === 'candle_side') {
                    foreach ($c['candle_whats'] as $x) {
                        $vals[] = ['label' => ['turn' => 'rejection or engulfing', 'engulfing' => 'engulfing', 'rejection' => 'rejection'][$x], 'ops' => [$with(['what' => $x])]];
                    }
                } elseif ($b['block'] === 'range_size') {
                    foreach ($c['range_max'] as $x) {
                        $vals[] = ['label' => 'at most '.$num($x).' ATR', 'ops' => [$with(['max_atr' => (float) $x])]];
                    }
                }
                $raw[] = ['id' => 'check_'.$w.'_'.$b['block'], 'name' => $name, 'long' => $name.' (check)', 'group' => 'settings', 'choice' => true, 'now' => 'as in the rule', 'values' => $vals];
            }
        }
        array_push($raw, ...$this->chartStart($ir, $c), ...$this->chartExits($ir, $c));
        $sig = ['1m' => 1, '3m' => 3, '5m' => 5, '15m' => 15, '30m' => 30, '1h' => 60, '4h' => 240, '1d' => 1440][$ir['tf'] ?? ''] ?? 0;
        $smaller = array_values(array_filter($c['entry_tfs'], fn ($t) => (['1m' => 1, '3m' => 3, '5m' => 5, '15m' => 15][$t] ?? 0) < $sig));
        if ($smaller !== [] && ($ir['entry']['block'] ?? null) === 'order') {
            $en = $ir['entry']['params'] ?? [];
            $plain = array_diff_key($en, array_flip(['wait_tf', 'confirm', 'within_min']));
            $nowE = ($en['wait_tf'] ?? 'none') === 'none' ? 'on the signal candle' : strtoupper($en['wait_tf']).', '.(($en['confirm'] ?? 'close_with') === 'turn' ? 'rejection or engulfing' : 'a candle the trade\'s way');
            $vals = [['label' => 'on the signal candle', 'ops' => [['at' => ['entry', 'params'], 'set' => $plain]]]];
            foreach (array_slice($smaller, 0, 2) as $t) {
                foreach ($c['confirms'] as $cf) {
                    $vals[] = ['label' => strtoupper($t).', '.($cf === 'turn' ? 'rejection or engulfing' : 'a candle the trade\'s way'),
                        'ops' => [['at' => ['entry', 'params'], 'set' => $plain + ['wait_tf' => $t, 'confirm' => $cf, 'within_min' => (int) $c['within_min']]]]];
                }
            }
            $raw[] = ['id' => 'entry_tf', 'name' => 'Entry', 'long' => 'Entry on a smaller timeframe', 'group' => 'settings', 'choice' => true, 'now' => $nowE, 'values' => $vals];
        }
        $out = [];
        foreach ($raw as $s) {
            $values = array_values(array_filter($s['values'], fn ($v) => $v['label'] === $s['now'] || $this->validator->validate(self::apply($ir, $v['ops'])) === []));
            if (count($values) > 1) {
                $at = array_search($s['now'], array_column($values, 'label'), true);
                $out[] = $s + ['at' => $at === false ? null : $at, 'values' => $values];
                $out[count($out) - 1]['values'] = $values;
            }
        }

        return $out;
    }

    /**
     * The start's own settings (owner 1 Jan 2027: "Every strategy can not pass … work like a data scientist": a search that only
     * moved target, stop and entry tried 59 versions of the same losing idea): what price does at the level / zone / line,
     * the start's candle size, each ticked level on or off, and the session it trades in. The start's kind is never swapped.
     */
    private function chartStart(array $ir, array $c): array
    {
        $out = [];
        $s0 = $ir['setup'][0] ?? null;
        if ($s0 === null || count($ir['setup']) !== 1) {
            return $out;
        }
        $p = $s0['params'] ?? [];
        $def = app(Vocabulary::class)->block($s0['block'])['params'] ?? [];
        if (isset($p['what'], $def['what']['values']) && count($def['what']['values']) > 1) {
            $label = fn ($v) => (string) ($def['what']['labels'][$v] ?? $v);
            $out[] = ['id' => 'start_what', 'name' => 'At the level', 'long' => 'What price does at it', 'group' => 'settings', 'choice' => true, 'now' => $label($p['what']),
                'values' => array_map(fn ($v) => ['label' => $label($v), 'ops' => [['at' => ['setup', 0, 'params', 'what'], 'set' => $v]]], $def['what']['values'])];
        }
        if (isset($p['tf']) && $p['tf'] === ($ir['tf'] ?? null)) {
            $tfs = array_values(array_unique([...$c['start_tfs'], $p['tf']]));
            $out[] = ['id' => 'start_tf', 'name' => 'Candles', 'long' => "The start's candle size", 'group' => 'settings', 'now' => strtoupper($p['tf']),
                'values' => array_map(fn ($t) => ['label' => strtoupper($t), 'ops' => [['at' => ['setup', 0, 'params', 'tf'], 'set' => $t], ['at' => ['tf'], 'set' => $t]]], $tfs)];
        }
        $items = array_values((array) ($p['items'] ?? []));
        if ($s0['block'] === 'level' && count($items) > 1) {
            foreach ($items as $it) {
                $name = ucfirst(MarkCatalog::levelWords((string) $it));
                $out[] = ['id' => 'start_item_'.preg_replace('/[^a-z0-9]+/', '_', strtolower((string) $it)), 'name' => $name, 'long' => $name.' (level)', 'group' => 'settings', 'now' => 'on',
                    'values' => [['label' => 'on', 'ops' => []], ['label' => 'off', 'ops' => [['at' => ['setup', 0, 'params', 'items'], 'set' => array_values(array_diff($items, [$it]))]]]]];
            }
        }
        $win = $s0['window'] ?? null;
        if (in_array($s0['block'], ['level', 'zone', 'trend_line', 'structure', 'candle_shape'], true) && (isset($win['session']) || $win === ['from' => '00:00', 'to' => '23:59'])) {
            $now = $win['session'] ?? '';
            $name = fn ($id) => $id === '' ? 'the whole day' : (string) (SessionCatalog::namedWindow($id)['name'] ?? $id);
            $ids = array_values(array_unique([$now, ...array_filter($c['windows'], fn ($id) => $id === '' || SessionCatalog::namedWindow($id) !== null)]));
            $out[] = ['id' => 'start_window', 'name' => 'Only during', 'long' => 'The session it trades in', 'group' => 'settings', 'choice' => true, 'now' => $name($now),
                'values' => array_map(fn ($id) => ['label' => $name($id), 'ops' => [['at' => ['setup', 0, 'window'], 'set' => $id === '' ? ['from' => '00:00', 'to' => '23:59'] : ['session' => $id]]]], $ids)];
        }

        return $out;
    }

    /** How long a trade may stay (time in trade) and how many a day: the rule's own, and neighbours. */
    private function chartExits(array $ir, array $c): array
    {
        $out = [];
        foreach ($ir['exit'] ?? [] as $i => $e) {
            if (($e['block'] ?? null) === 'time_in_trade') {
                $now = (int) ($e['params']['minutes'] ?? 0);
                $mins = array_values(array_unique([...$c['hold_minutes'], $now]));
                sort($mins);
                $vals = array_map(fn ($m) => ['label' => $m.' minutes', 'ops' => [['at' => ['exit', $i, 'params', 'minutes'], 'set' => $m]]], $mins);
                $vals[] = ['label' => 'no time limit', 'ops' => [['at' => ['exit'], 'set' => array_values(array_filter($ir['exit'], fn ($x, $k) => $k !== $i, ARRAY_FILTER_USE_BOTH))]]];
                $out[] = ['id' => 'hold_min', 'name' => 'Time in trade', 'long' => 'Close after this long in the trade', 'group' => 'settings', 'now' => $now.' minutes', 'values' => $vals];
            }
        }
        // from the loss split (owner 1 Jan 2027, "analyse all losing trades and find the cause"): losers that first went +1R,
        // and one side doing all the losing; both are tried here and judged like everything else
        if (($ir['manage'] ?? []) === []) {
            $out[] = ['id' => 'breakeven', 'name' => 'Stop to entry', 'long' => 'Move the stop to the entry price at', 'group' => 'settings', 'now' => 'never',
                'values' => [['label' => 'never', 'ops' => []], ...array_map(fn ($r) => ['label' => 'at +'.rtrim(rtrim(number_format($r, 1), '0'), '.').'R',
                    'ops' => [['at' => ['manage'], 'set' => [['block' => 'manage', 'params' => ['kind' => 'breakeven', 'at_r' => (float) $r]]]]]], $c['breakeven_r'])]];
        }
        if (($ir['side'] ?? 'both') === 'both' && ($ir['direction_from'] ?? null) !== null) {
            $out[] = ['id' => 'side', 'name' => 'Trades', 'long' => 'Buys, sells or both', 'group' => 'settings', 'choice' => true, 'now' => 'buys and sells',
                'values' => array_map(fn ($v, $l) => ['label' => $l, 'ops' => [['at' => ['side'], 'set' => $v]]], ['both', 'long', 'short'], ['buys and sells', 'buys only', 'sells only'])];
        }
        $n = (int) ($ir['max_trades_per_day'] ?? 1);
        $out[] = ['id' => 'trades_day', 'name' => 'Trades a day', 'long' => 'At most this many trades a day', 'group' => 'settings', 'now' => (string) $n,
            'values' => array_map(fn ($k) => ['label' => (string) $k, 'ops' => [['at' => ['max_trades_per_day'], 'set' => $k]]], array_values(array_unique([...$c['trades_per_day'], $n])))];

        return $out;
    }

    private function blockLabel(string $block): string
    {
        return (string) (app(Vocabulary::class)->block($block)['label'] ?? str_replace('_', ' ', $block));
    }

    /** The rule with these edits made. */
    public static function apply(array $ir, array $ops): array
    {
        $ir = RuleChanges::normal($ir);
        foreach ($ops as $op) {
            $ref = &$ir;
            foreach ($op['at'] as $i => $k) {
                if (($op['cut'] ?? false) && $i === count($op['at']) - 1) {
                    unset($ref[$k]);

                    continue 2;
                }
                if (! isset($ref[$k])) {
                    $ref[$k] = [];
                }
                $ref = &$ref[$k];
            }
            if (isset($op['add'])) {
                $ref = [...$ref, ...$op['add']];
            } elseif (isset($op['by'])) {
                $ref = [...array_values(array_filter($ref, fn ($x) => ($x[$op['by']] ?? null) !== $op['id'])), ...($op['set'] === null ? [] : [$op['set']])];
            } else {
                $ref = $op['set'];
            }
            unset($ref);
        }
        if (($ir['day_limits'] ?? null) === []) {
            unset($ir['day_limits']);
        }

        return RuleChanges::normal($ir);
    }

    /** The rule of one combination: setting id => place of its value; a setting not named keeps the rule's own. */
    public static function rule(array $ir, array $space, array $choice): array
    {
        $ops = [];
        foreach ($space as $s) {
            if (isset($choice[$s['id']])) {
                array_push($ops, ...$s['values'][$choice[$s['id']]]['ops']);
            }
        }

        return self::apply($ir, $ops);
    }

    /**
     * Two values that are fine alone but not together (a leg that may enter again after the trade has closed).
     *
     * @param  array<string, list<int>>  $chosen  setting id => the values that may be tried
     * @return list<array{0: string, 1: int, 2: string, 3: int}>
     */
    public function clashes(array $ir, array $space, array $chosen): array
    {
        $ids = array_column($space, 'id');
        $out = [];
        foreach ($ids as $i => $a) {
            foreach (array_slice($ids, $i + 1) as $b) {
                foreach ($chosen[$a] ?? [] as $x) {
                    foreach ($chosen[$b] ?? [] as $y) {
                        if ($this->validator->validate(self::rule($ir, $space, [$a => $x, $b => $y])) !== []) {
                            $out[] = [$a, $x, $b, $y];
                        }
                    }
                }
            }
        }

        return $out;
    }

    /** A start at a clock time, or some minutes into the market's day. */
    private function start(array $ir, array $s): ?array
    {
        $hours = SessionCatalog::clockHours($ir['market'] ?? null);
        $i = array_search('at_time', array_column($ir['setup'] ?? [], 'block'), true);
        if ($hours === null || $i === false || count($ir['setup']) !== 1) {
            return null;
        }
        $st = $ir['setup'][$i];
        $after = (int) ($st['params']['after_min'] ?? 0);
        $clock = $st['window']['from'] ?? null;
        if ($clock === null && $this->opensAt($st['window'] ?? [], $hours['open'], $ir['market']) === false) {
            return null;
        }
        $values = array_map(fn ($m) => ['label' => self::plus($hours['open'], $m), 'ops' => [$clock === null
            ? ['at' => ['setup', $i, 'params', 'after_min'], 'set' => $m]
            : ['at' => ['setup', $i, 'window', 'from'], 'set' => self::plus($hours['open'], $m - $after)]]], $s['minutes_after_open']);

        return [self::plus($clock ?? $hours['open'], $after), $values];
    }

    private function opensAt(array $window, string $open, string $market): bool
    {
        foreach (SessionCatalog::sessionStarts($market) as $w) {
            if ($w['id'] === ($window['session'] ?? null)) {
                return ! isset($window['part']) && $w['open'] === $open;
            }
        }

        return false;
    }

    private function close(array $ir, array $s): ?array
    {
        $hours = SessionCatalog::clockHours($ir['market'] ?? null);
        $now = collect($ir['exit'] ?? [])->firstWhere('block', 'time_exit')['params']['at'] ?? null;
        if ($hours === null || $now === null) {
            return null;
        }
        $end = str_starts_with((string) $ir['market'], 'mcx') ? SessionCatalog::catalog()['indian']['mcx']['close']['us_dst'] : $hours['close'];  // MCX: its earlier, summer close, so a time works all year

        return [$now, array_map(fn ($m) => ['label' => $at = self::plus($end, -$m), 'ops' => [
            ['at' => ['exit'], 'by' => 'block', 'id' => 'time_exit', 'set' => ['block' => 'time_exit', 'params' => ['at' => $at]]]]], $s['minutes_before_close'])];
    }

    private function money(array $ir, array $s): array
    {
        $exits = array_column($ir['position']['exits'] ?? [], 'value', 'kind');
        $kind = collect([$s['id'].'_inr', $s['id'].'_pct_of_premium'])->first(fn ($k) => isset($exits[$k])) ?? $s['id'].'_inr';
        $now = $exits[$kind] ?? null;
        $words = fn ($v) => str_ends_with($kind, '_inr') ? '₹'.IrRenderer::inr($v) : (float) $v.'%';
        $op = fn ($v) => ['at' => ['position', 'exits'], 'by' => 'kind', 'id' => $kind, 'set' => $v === null ? null : ['kind' => $kind, 'value' => $v]];
        $values = array_map(fn ($t) => ['label' => $words($v = self::nice($t * ($now ?? $s['if_unset_inr']), (float) $t === 1.0)), 'ops' => [$op($v)]], $s['times']);
        if ($s['none'] || $now === null) {
            $values[] = ['label' => 'none', 'ops' => [$op(null)]];
        }

        return [$now === null ? 'none' : $words($now), $values];
    }

    /** @return list<int> the legs whose stop and strike a search moves: the sold options, else every option leg */
    private static function legs(array $ir): array
    {
        $opts = array_filter($ir['position']['legs'] ?? [], fn ($lg) => ! in_array($lg['kind'] ?? null, OptionCatalog::FUTURES, true));
        $sold = array_filter($opts, fn ($lg) => ($lg['side'] ?? null) === 'sell');

        return array_keys($sold ?: $opts);
    }

    private function legStop(array $ir, array $s): ?array
    {
        $legs = self::legs($ir);
        if ($legs === []) {
            return null;
        }
        $of = fn (int $i) => $ir['position']['legs'][$i]['exit'] ?? [];
        $now = array_values(array_unique(array_map(fn ($i) => isset($of($i)['stop']) ? OptionCatalog::amountWords($of($i)['stop']) : 'none', $legs)));
        $words = count($now) === 1 ? $now[0] : (count(preg_grep('/%$/', $now)) === count($now) ? str_replace('%', '', implode(' / ', $now)).'%' : implode(' / ', $now));
        $ops = fn ($pct) => array_merge(...array_map(fn ($i) => $pct === null ? [['at' => ['position', 'legs', $i, 'exit', 'stop'], 'cut' => true]]
            : [['at' => ['position', 'legs', $i, 'exit', 'then'], 'set' => $of($i)['then'] ?? 'stay'], ['at' => ['position', 'legs', $i, 'exit', 'stop'], 'set' => ['unit' => 'pct', 'value' => $pct]]], $legs));

        return [$words, [...array_map(fn ($p) => ['label' => $p.'%', 'ops' => $ops($p)], $s['pct']), ...($s['none'] ? [['label' => 'none', 'ops' => $ops(null)]] : [])]];
    }

    /** The price of the options sold, for legs chosen by their price ("near ₹4"). */
    private function premium(array $ir, array $s): ?array
    {
        $legs = self::legs($ir);
        $of = fn (int $i) => $ir['position']['legs'][$i]['strike'] ?? [];
        if ($legs === [] || array_filter($legs, fn ($i) => ($of($i)['rule'] ?? null) !== 'premium') !== [] || count(array_unique(array_map(fn ($i) => (float) $of($i)['inr'], $legs))) > 1) {
            return null;
        }
        $now = $of($legs[0])['inr'];

        return ['₹'.OptionCatalog::num($now), array_map(fn ($t) => ['label' => '₹'.OptionCatalog::num($v = self::nice($t * $now, (float) $t === 1.0)), 'ops' => array_map(
            fn ($i) => ['at' => ['position', 'legs', $i, 'strike'], 'set' => ['rule' => 'premium', 'inr' => $v]], $legs)], $s['times'])];
    }

    /** How many trading days before the expiry the trade closes. */
    private function leave(array $ir, array $s): ?array
    {
        if (! OptionCatalog::held($ir)) {
            return null;
        }
        $now = array_column($ir['position']['exits'] ?? [], 'value', 'kind')['before_expiry_days'] ?? null;
        $words = fn (?int $n) => $n === null ? 'at expiry' : $n.' '.($n === 1 ? 'day' : 'days');

        return [$words($now), array_map(fn ($n) => ['label' => $words($n), 'ops' => [['at' => ['position', 'exits'], 'by' => 'kind', 'id' => 'before_expiry_days',
            'set' => $n === null ? null : ['kind' => 'before_expiry_days', 'value' => $n]]]], $s['none'] ? [null, ...$s['days']] : $s['days'])];
    }

    private function legTarget(array $ir, array $s): ?array
    {
        $legs = self::legs($ir);
        $of = fn (int $i) => $ir['position']['legs'][$i]['exit'] ?? [];
        $now = array_values(array_unique(array_map(fn ($i) => isset($of($i)['target']) ? OptionCatalog::amountWords($of($i)['target']) : 'none', $legs)));
        if ($legs === []) {
            return null;
        }
        $ops = fn ($pct) => array_merge(...array_map(fn ($i) => $pct === null ? [['at' => ['position', 'legs', $i, 'exit', 'target'], 'cut' => true]]
            : [['at' => ['position', 'legs', $i, 'exit', 'then'], 'set' => $of($i)['then'] ?? 'stay'], ['at' => ['position', 'legs', $i, 'exit', 'target'], 'set' => ['unit' => 'pct', 'value' => $pct]]], $legs));

        return [implode(' / ', $now), [...array_map(fn ($p) => ['label' => $p.'%', 'ops' => $ops($p)], $s['pct']), ...($s['none'] ? [['label' => 'none', 'ops' => $ops(null)]] : [])]];
    }

    /** Once this profit was reached, never below the part kept (the rule's own part, else half). */
    private function lock(array $ir, array $s): array
    {
        $own = collect($ir['position']['exits'] ?? [])->first(fn ($x) => str_starts_with($x['kind'], 'lock_'));
        $kind = $own['kind'] ?? 'lock_inr';
        $from = $own['value'] ?? $s['if_unset_inr'];
        $part = $own ? ($own['keep'] ?? 0) / $own['value'] : $s['keep'];
        $words = fn ($v, $keep) => $kind === 'lock_inr' ? '₹'.IrRenderer::inr($v).' / '.IrRenderer::inr($keep) : (float) $v.' / '.(float) $keep.'%';
        $values = [];
        foreach ($s['times'] as $t) {
            $v = self::nice($t * $from, (float) $t === 1.0);
            $keep = (float) $t === 1.0 && $own ? ($own['keep'] ?? 0) : ($part > 0 ? self::nice($part * $v, false) : 0);
            $values[] = ['label' => $words($v, $keep), 'ops' => [['at' => ['position', 'exits'], 'by' => 'kind', 'id' => $kind, 'set' => ['kind' => $kind, 'value' => $v, 'keep' => $keep]]]];
        }
        $values[] = ['label' => 'none', 'ops' => [['at' => ['position', 'exits'], 'by' => 'kind', 'id' => $kind, 'set' => null]]];

        return [$own ? $words($own['value'], $own['keep'] ?? 0) : 'none', $values];
    }

    private function again(array $ir, array $s): ?array
    {
        $legs = self::legs($ir);
        $hours = SessionCatalog::clockHours($ir['market'] ?? null);
        $rules = array_map(fn ($i) => $ir['position']['legs'][$i]['exit'] ?? [], $legs);
        if ($legs === [] || $hours === null || in_array('close', array_column($rules, 'then'), true)) {
            return null;
        }
        $a = array_column($rules, 'again')[0] ?? ['how' => 'first_price', 'until' => self::plus($hours['close'], -OptionCatalog::legExits()['defaults']['again_minutes_before_end'])];
        $words = fn (int $n) => ['no', 'once', 'twice'][$n] ?? $n.' times';
        $now = array_values(array_unique(array_map(fn ($r) => $words((int) ($r['again']['times'] ?? 0)), $rules)));

        return [implode(' / ', $now), array_map(fn ($n) => ['label' => $words($n), 'ops' => array_map(fn ($i) => $n === 0
            ? ['at' => ['position', 'legs', $i, 'exit', 'again'], 'cut' => true]
            : ['at' => ['position', 'legs', $i, 'exit', 'again'], 'set' => ['times' => $n] + $a], $legs)], $s['times'])];
    }

    /** Sold strikes counted from the price, moved the same distance away from it on every sold leg. */
    private function strikes(array $ir, array $s): ?array
    {
        $legs = array_values(array_filter(self::legs($ir), fn ($i) => $ir['position']['legs'][$i]['side'] === 'sell'));
        $of = fn (int $i) => $ir['position']['legs'][$i];
        if ($legs === [] || array_filter($legs, fn ($i) => ($of($i)['strike']['rule'] ?? null) !== 'atm') !== []) {
            return null;
        }
        $away = fn (int $i) => $of($i)['kind'] === 'PE' ? -1 : 1;
        $now = array_values(array_unique(array_map(fn ($i) => (int) ($of($i)['strike']['n'] ?? 0) * $away($i), $legs)));
        $words = fn (int $n) => $n === 0 ? 'nearest' : ($n > 0 ? self::steps($ir, $n).' away' : self::steps($ir, -$n).' closer');

        return [implode(' / ', array_map($words, $now)), array_map(fn ($n) => ['label' => $words($n), 'ops' => array_map(
            fn ($i) => ['at' => ['position', 'legs', $i, 'strike'], 'set' => ['rule' => 'atm', 'n' => $n * $away($i)]], $legs)], $s['steps'])];
    }

    /** A bought option behind every sold one, so a big move costs a fixed amount at most. */
    private function hedge(array $ir, array $s): ?array
    {
        $all = $ir['position']['legs'] ?? [];
        if (OpenFor::long($ir) && $all !== [] && count($all) * 2 <= OptionCatalog::MAX_LEGS
            && array_filter($all, fn ($lg) => ($lg['side'] ?? null) !== 'sell' || ($lg['strike']['rule'] ?? null) !== 'premium') === []) {  // sold by price: the hedge is a cheaper option of the same kind
            $price = fn (array $lg, float $t) => max(0.5, self::nice($t * $lg['strike']['inr'], false));

            return ['none', array_map(fn ($t) => (float) $t === 0.0 ? ['label' => 'none', 'ops' => []] : ['label' => 'options near ₹'.OptionCatalog::num($price($all[0], $t)),
                'ops' => [['at' => ['position', 'legs'], 'add' => array_map(fn ($lg) => ['side' => 'buy', 'strike' => ['rule' => 'premium', 'inr' => $price($lg, $t)]] + array_diff_key($lg, ['exit' => 1]), $all)]]], $s['price_times'])];
        }
        $step = OptionCatalog::underlying((string) ($ir['position']['underlying'] ?? ''))['strike_step'] ?? null;
        if ($step === null || array_filter($all, fn ($lg) => ($lg['side'] ?? null) !== 'sell' || ! in_array($lg['kind'] ?? null, ['CE', 'PE', 'signal', 'signal_opposite'], true)) !== []
            || count($all) * 2 > OptionCatalog::MAX_LEGS) {
            return null;
        }
        $behind = fn (int $n) => array_map(fn ($i) => ['side' => 'buy', 'strike' => ['rule' => 'from_leg', 'points' => $n * $step, 'leg' => $i + 1]]
            + array_diff_key($all[$i], ['exit' => 1]), array_keys($all));

        return ['none', array_map(fn ($n) => $n === 0 ? ['label' => 'none', 'ops' => []]
            : ['label' => self::steps($ir, $n).' away', 'ops' => [['at' => ['position', 'legs'], 'add' => $behind($n)]]], $s['steps'])];
    }

    private function skip(array $ir, array $s): array
    {
        $on = $ir['day_limits']['skip_expiry'] ?? null;
        $kind = $on ?? (in_array('week', array_map(fn ($lg) => $lg['expiry']['rule'] ?? null, $ir['position']['legs'] ?? []), true) ? 'week' : 'month');

        return [$on === null ? 'none' : 'expiry', array_map(fn ($d) => ['label' => $d, 'ops' => [$d === 'none'
            ? ['at' => ['day_limits', 'skip_expiry'], 'cut' => true] : ['at' => ['day_limits', 'skip_expiry'], 'set' => $kind]]], $s['days'])];
    }

    /** "100" points where the strike step is fixed, else "2 strikes". */
    private static function steps(array $ir, int $n): string
    {
        $step = OptionCatalog::underlying((string) ($ir['position']['underlying'] ?? ''))['strike_step'] ?? null;

        return $step ? (string) ($n * $step) : $n.' '.($n === 1 ? 'strike' : 'strikes');
    }

    private static function plus(string $hm, int $minutes): string
    {
        [$h, $m] = array_map('intval', explode(':', $hm));

        return sprintf('%02d:%02d', intdiv($t = ($h * 60 + $m + $minutes + 1440) % 1440, 60), $t % 60);
    }

    /** Two figures are enough for a limit: 999.9 is 1000. The rule's own value stays as it is. */
    private static function nice(float $v, bool $own): int|float
    {
        $v = $own ? $v : round($v, 1 - (int) floor(log10($v)));

        return $v == (int) $v ? (int) $v : $v;
    }
}
