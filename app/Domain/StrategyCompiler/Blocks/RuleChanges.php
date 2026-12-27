<?php

namespace App\Domain\StrategyCompiler\Blocks;

/**
 * What changed from one rule to the next, setting by setting in plain words (mockup 128, owner 26 Dec 2026), and the
 * first rule with only that one change made (`ir`), so Sentinel can measure each change on its own. `ir` is null when
 * the change can't be tested alone. Whatever the settings here don't name shows as "Other settings", never nothing.
 */
final class RuleChanges
{
    private const LABELS_ONLY = ['name', 'key', 'source', 'ir_version', 'vocabulary_version'];

    private const EXIT_LABELS = ['profit_inr' => 'Profit limit', 'profit_pct_of_premium' => 'Profit limit, % of premium', 'loss_inr' => 'Loss limit',
        'loss_pct_of_premium' => 'Loss limit, % of premium', 'lock_inr' => 'Profit lock', 'lock_pct_of_premium' => 'Profit lock, % of premium',
        'half_inr' => 'Take half off', 'half_pct_of_premium' => 'Take half off, % of premium', 'before_expiry_days' => 'Close before expiry'];

    private const LEG_LABELS = ['stop' => 'stop', 'trail' => 'trailing stop', 'target' => 'target', 'at' => 'closing time'];

    public function __construct(private readonly IrRenderer $renderer, private readonly IrHasher $hasher, private readonly IrValidator $validator)
    {
    }

    /** @return list<array{label: string, old: string, new: string, ir: ?array}> */
    public function between(array $a, array $b): array
    {
        [$from, $to] = [self::canon($a), self::canon($b)];
        [$was, $now] = [$this->settings($from, $to), $this->settings($to, $from)];
        $out = [];
        $all = $from;
        foreach (array_keys($now + $was) as $k) {
            [$x, $y] = [$was[$k] ?? null, $now[$k] ?? null];
            if ($this->same($x['value'] ?? null, $y['value'] ?? null)) {
                continue;
            }
            $s = $y ?? $x;
            $all = $s['set']($all, $y['value'] ?? null);
            $out[] = ['key' => $k, 'label' => $s['label'], 'old' => $x['words'] ?? 'none', 'new' => $y['words'] ?? 'none',
                'set' => fn (array $ir) => $s['set']($ir, $y['value'] ?? null), 'alone' => $s['alone'] ?? true];
        }
        $out = $this->merged($out, $to);
        $out = array_map(fn ($c) => ['label' => $c['label'], 'old' => $c['old'], 'new' => $c['new'] === $c['old'] ? 'changed' : $c['new'],
            'ir' => $c['alone'] ? $this->alone($c['set']($from), $a) : null], $out);
        if (! $this->same(self::rule($all), self::rule($to))) {
            $out[] = ['label' => 'Other settings', 'old' => '', 'new' => 'changed', 'ir' => null];
        }

        return $out;
    }

    /** The first rule with one change, as a rule Sentinel can run; null when the blocks refuse it or nothing moves. */
    private function alone(array $ir, array $a): ?array
    {
        $ir = self::whole($ir);

        return $this->validator->validate($ir) === [] && ! $this->same($ir, self::whole(self::canon($a))) ? $ir : null;
    }

    /**
     * Every setting of a rule as [label, value, words, set]; $other decides what can be compared piece by piece.
     *
     * @return array<string, array{label: string, value: mixed, words: string, set: callable, alone?: bool}>
     */
    private function settings(array $ir, array $other): array
    {
        $full = self::whole($ir);
        $out = [];
        $plain = function (string $k, string $label, string $words, bool $alone = true) use (&$out, $ir) {
            $out[$k] = ['label' => $label, 'value' => $ir[$k] ?? null, 'words' => $words, 'set' => self::setter($k), 'alone' => $alone];
        };
        $plain('market', 'Market', strtoupper((string) ($ir['market'] ?? '')), false);
        $plain('tf', 'Candles', strtoupper((string) ($ir['tf'] ?? '')));
        $plain('tz', 'Time zone', (string) ($ir['tz'] ?? ''));
        $plain('days', 'Days', $this->renderer->days($ir['days'] ?? []));
        $plain('max_trades_per_day', 'Trades a day', 'at most '.($ir['max_trades_per_day'] ?? 1));
        $plain('side', 'Direction', ['long' => 'buys only', 'short' => 'sells only'][$ir['side'] ?? 'both'] ?? 'both ways');
        $plain('day_limits', 'Day limits', $this->renderer->dayLimits($ir['day_limits'] ?? []) ?: 'none');

        $blocks = fn (array $x) => array_column($x['setup'] ?? [], 'block');
        if ($blocks($ir) === $blocks($other)) {
            foreach ($ir['setup'] ?? [] as $i => $st) {
                if ($st['block'] === 'at_time' && isset($st['window']['from'], $other['setup'][$i]['window']['from'])) {
                    foreach (['from' => 'Start time', 'to' => 'Last start'] as $w => $label) {
                        $out["setup.$i.$w"] = ['label' => $label, 'value' => $st['window'][$w] ?? null, 'words' => (string) ($st['window'][$w] ?? 'none'),
                            'set' => self::setter('setup', $i, 'window', $w)];
                        unset($st['window'][$w]);
                    }
                    $st['window'] = array_filter($st['window'] ?? []);
                    $out["setup.$i"] = ['label' => 'Start check', 'value' => $st, 'words' => $this->renderer->step($full, $i),
                        'set' => function (array $x, $v) use ($i) {
                            $x['setup'][$i] = ['window' => ($v['window'] ?? []) + ($x['setup'][$i]['window'] ?? [])] + $v;

                            return $x;
                        }];

                    continue;
                }
                $out["setup.$i"] = ['label' => 'Step '.($i + 1), 'value' => $st, 'words' => $this->renderer->step($full, $i), 'set' => self::setter('setup', $i)];
            }
            $n = array_search($ir['direction_from'] ?? null, array_column($ir['setup'] ?? [], 'id'), true);
            $plain('direction_from', 'Direction comes from', $n === false ? 'no step' : 'step '.($n + 1));
        } else {
            $out['setup'] = ['label' => 'How a trade starts', 'value' => ['setup' => $ir['setup'] ?? [], 'direction_from' => $ir['direction_from'] ?? null],
                'words' => $this->renderer->trigger($full, true)['start'], 'set' => fn (array $x, $v) => array_merge($x, $v ?? [])];
        }
        $ways = array_column($this->renderer->wayWords($full), null, 'side');
        foreach (['long' => 'Buy if', 'short' => 'Sell if', 'any' => 'Trade if'] as $side => $label) {
            $mine = fn (array $x) => array_values(array_filter($x['ways'] ?? [], fn ($w) => ($w['side'] ?? null) === $side));
            if ($mine($ir) !== []) {
                $out["ways.$side"] = ['label' => $label, 'value' => $mine($ir), 'words' => $ways[$side]['text'] ?? 'none', 'set' => function (array $x, $v) use ($side) {
                    $x['ways'] = [...array_values(array_filter($x['ways'] ?? [], fn ($w) => ($w['side'] ?? null) !== $side)), ...($v ?? [])];

                    return $x['ways'] === [] ? array_diff_key($x, ['ways' => 1]) : $x;
                }];
            }
        }
        foreach (['entry' => 'Entry', 'stop' => 'Stop', 'target' => 'Target'] as $k => $label) {
            $plain($k, $label, isset($ir[$k]) ? $this->renderer->words($full[$k], $full) : 'none');
        }
        foreach (['exit', 'manage'] as $part) {
            foreach ($ir[$part] ?? [] as $x) {
                [$label, $words] = match ($x['block']) {
                    'time_exit' => ['Close time', (string) ($x['params']['at'] ?? '')],
                    'time_in_trade' => ['Longest time open', OpenFor::words((int) ($x['params']['minutes'] ?? 0))],
                    'signal_flip' => ['When the signal flips', 'close'],
                    default => [$part === 'exit' ? 'Exit' : 'While it is open', $this->renderer->words($x, $full)],
                };
                $n = count(array_filter(array_keys($out), fn ($k) => str_starts_with($k, "$part.{$x['block']}")));
                $out["$part.{$x['block']}.$n"] = ['label' => $label, 'value' => $x, 'words' => $words, 'set' => self::listSetter($part, 'block', $x['block'], $n)];
            }
        }

        return $out + $this->position($ir, $other) + $this->money($ir);
    }

    private function position(array $ir, array $other): array
    {
        $pos = $ir['position'] ?? null;
        if (! is_array($pos)) {
            return [];
        }
        $out = [];
        foreach (['instrument' => 'Trade', 'underlying' => 'Instrument', 'size' => 'Contract size', 'prices' => 'Prices used', 'roll' => 'Roll'] as $k => $label) {
            if (isset($pos[$k])) {
                $v = is_array($pos[$k]) ? (string) ($pos[$k]['rule'] ?? '') : (string) $pos[$k];
                $out["position.$k"] = ['label' => $label, 'value' => $pos[$k], 'words' => str_replace('_', ' ', $v), 'set' => self::setter('position', $k)];
            }
        }
        $legs = array_values($pos['legs'] ?? []);
        $pieces = count($legs) === count($other['position']['legs'] ?? []);
        if (! $pieces) {
            $out['position.legs'] = ['label' => 'Legs', 'value' => $legs, 'words' => implode('; ', array_map(OptionCatalog::legName(...), $legs)), 'set' => self::setter('position', 'legs')];
        }
        foreach ($pos['exits'] ?? [] as $x) {
            $v = str_ends_with($x['kind'], '_inr') ? fn ($n) => '₹'.IrRenderer::inr($n) : fn ($n) => (float) $n.'%';
            $out['exits.'.$x['kind']] = ['label' => self::EXIT_LABELS[$x['kind']] ?? $x['kind'], 'value' => $x, 'set' => self::listSetter('position', 'kind', $x['kind'], 0, 'exits'),
                'words' => match (true) {
                    str_starts_with($x['kind'], 'lock_') => 'keeps '.$v($x['keep'] ?? 0).' from '.$v($x['value']),
                    $x['kind'] === 'before_expiry_days' => $x['value'].' '.((int) $x['value'] === 1 ? 'day' : 'days'),
                    default => $v($x['value']),
                }];
        }
        foreach ($pieces ? $legs : [] as $i => $lg) {
            $rule = $lg['exit'] ?? [];
            $core = array_diff_key($lg, ['exit' => 1]);
            $out["leg.$i"] = ['label' => 'Leg '.($i + 1), 'value' => $core, 'words' => OptionCatalog::legWords($core), 'set' => function (array $x, $v) use ($i) {
                $x['position']['legs'][$i] = $v + array_intersect_key($x['position']['legs'][$i], ['exit' => 1]);

                return $x;
            }];
            $who = $this->legShort($legs, $i);
            foreach (self::LEG_LABELS as $k => $label) {
                if (isset($rule[$k])) {
                    $out["rule.$k.$i"] = ['label' => $who.' '.$label, 'value' => $rule[$k], 'words' => is_array($rule[$k]) ? OptionCatalog::amountWords($rule[$k]) : $rule[$k],
                        'set' => self::setter('position', 'legs', $i, 'exit', $k)];
                }
            }
            if (isset($rule['then'])) {
                $words = array_column(OptionCatalog::legExits()['then'], 'words', 'id')[$rule['then']] ?? $rule['then'];
                $out["rule.then.$i"] = ['label' => $who.' stops, the others', 'value' => $rule['then'], 'words' => str_replace('the others ', '', $words), 'set' => self::setter('position', 'legs', $i, 'exit', 'then')];
            }
            if ($a = $rule['again'] ?? null) {
                $out["rule.again.$i"] = ['label' => $who.' enters again', 'value' => $a, 'set' => self::setter('position', 'legs', $i, 'exit', 'again'),
                    'words' => ($a['times'] === 1 ? 'once' : $a['times'].' times').($a['how'] === 'new_strike' ? ', '.($a['minutes'] ?? 0).' minutes later' : '').', until '.$a['until']];
            }
        }

        return $out;
    }

    private function money(array $ir): array
    {
        $out = [];
        foreach (['wallet' => 'Wallet', 'size' => 'Money at risk', 'leverage' => 'Leverage', 'test_wallet' => 'Test wallet'] as $k => $label) {
            if (isset($ir['money'][$k])) {
                $v = $ir['money'][$k];
                $sign = PerpRules::wallet($ir['money']['wallet'] ?? null)['symbol'] ?? '';
                $out["money.$k"] = ['label' => $label, 'value' => $v, 'set' => self::setter('money', $k), 'alone' => false, 'words' => match ($k) {
                    'size' => ($v['mode'] ?? '') === 'pct' ? (float) $v['value'].'% of the wallet' : $sign.number_format((float) $v['value']),
                    'leverage' => (float) $v.'×',
                    'test_wallet' => $sign.number_format((float) $v),
                    default => (string) (PerpRules::wallet($v)['name'] ?? $v),
                }];
            }
        }

        return $out;
    }

    /** The same change on every option leg is one change: "Stop on each leg". */
    private function merged(array $changes, array $to): array
    {
        $legs = count(array_filter($to['position']['legs'] ?? [], fn ($lg) => ! in_array($lg['kind'] ?? null, OptionCatalog::FUTURES, true)));
        $out = [];
        foreach ($changes as $c) {
            if (! preg_match('/^rule\.(\w+)\.\d+$/', $c['key'], $m)) {
                $out[] = $c;

                continue;
            }
            $like = array_values(array_filter($changes, fn ($x) => str_starts_with($x['key'], "rule.{$m[1]}.") && $x['old'] === $c['old'] && $x['new'] === $c['new']));
            if ($legs < 2 || count($like) < $legs) {
                $out[] = $c;
            } elseif ($like[0]['key'] === $c['key']) {
                $out[] = ['label' => match ($m[1]) {
                    'then' => 'When a leg stops, the others', 'again' => 'Enter again after a stop', default => ucfirst(self::LEG_LABELS[$m[1]]).' on each leg',
                }, 'set' => fn (array $ir) => array_reduce($like, fn ($x, $l) => $l['set']($x), $ir)] + $c;
            }
        }

        return $out;
    }

    private function legShort(array $legs, int $i): string
    {
        $names = array_map(fn ($lg) => ['CE' => 'Call', 'PE' => 'Put'][$lg['kind'] ?? ''] ?? null, $legs);

        return $names[$i] !== null && count(array_keys($names, $names[$i], true)) === 1 ? $names[$i] : 'Leg '.($i + 1);
    }

    /** The rule in one written form: every leg carries its own exit rule (Python publiclab/search.normal keeps it). */
    public static function normal(array $ir): array
    {
        return self::whole(self::canon($ir));
    }

    /** One form for one meaning: each leg carries its own rule, and "the rule's own candles" is a sign, not a copy of tf. */
    private static function canon(array $ir): array
    {
        $ir = self::frames($ir, $ir['tf'] ?? null, '@');
        if (is_array($pos = $ir['position'] ?? null)) {
            foreach ($pos['legs'] ?? [] as $i => $lg) {
                $rule = OptionCatalog::legRule($pos, $lg) ?? [];
                if (! isset($rule['stop']) && ! isset($rule['trail'])) {
                    $rule['then'] = 'stay';
                }
                $ir['position']['legs'][$i]['exit'] = $rule;
            }
            unset($ir['position']['leg_rules'], $ir['position']['leg_stop'], $ir['position']['template']);
        }

        return $ir;
    }

    /** canon() back to a rule Sentinel can run. */
    private static function whole(array $ir): array
    {
        $ir = self::frames($ir, '@', $ir['tf'] ?? null);
        foreach ($ir['position']['legs'] ?? [] as $i => $lg) {
            $rule = $lg['exit'] ?? [];
            if (! isset($rule['stop']) && ! isset($rule['trail'])) {
                $rule['then'] = 'stay';
                unset($rule['again']);
            }
            if (array_keys($rule) === ['then']) {
                unset($ir['position']['legs'][$i]['exit']);
            } else {
                $ir['position']['legs'][$i]['exit'] = $rule + ['then' => 'stay'];
            }
        }

        return $ir;
    }

    private static function frames(array $ir, ?string $from, ?string $to): array
    {
        $swap = function (array $b) use ($from, $to) {
            if ($from !== null && ($b['params']['tf'] ?? null) === $from) {
                $b['params']['tf'] = $to;
            }

            return $b;
        };
        $ir['setup'] = array_map($swap, $ir['setup'] ?? []);
        foreach ($ir['ways'] ?? [] as $i => $w) {
            $ir['ways'][$i]['all'] = array_map($swap, $w['all'] ?? []);
        }

        return $ir;
    }

    /** The parts that decide trades: names, format numbers and the order of the exits aside. */
    private static function rule(array $ir): array
    {
        $by = fn (string $k) => fn ($x, $y) => ($x[$k] ?? '') <=> ($y[$k] ?? '');
        if (is_array($ir['exit'] ?? null)) {
            usort($ir['exit'], $by('block'));
        }
        if (is_array($ir['position'] ?? null)) {
            $exits = $ir['position']['exits'] ?? [];
            usort($exits, $by('kind'));
            $ir['position'] = array_filter(['exits' => $exits] + $ir['position'], fn ($v) => $v !== null && $v !== []);
        }

        return array_filter(array_diff_key($ir, array_flip(self::LABELS_ONLY)), fn ($v) => $v !== null && $v !== []);
    }

    private function same(mixed $x, mixed $y): bool
    {
        return $this->hasher->hash([$x]) === $this->hasher->hash([$y]);
    }

    private static function setter(string|int ...$path): callable
    {
        return function (array $ir, $v) use ($path) {
            $ref = &$ir;
            foreach (array_slice($path, 0, -1) as $k) {
                $ref[$k] ??= [];
                $ref = &$ref[$k];
            }
            if ($v === null) {
                unset($ref[end($path)]);
            } else {
                $ref[end($path)] = $v;
            }

            return $ir;
        };
    }

    /** Puts, replaces or removes the $n-th item of its kind in a list (ir.exit, position.exits). */
    private static function listSetter(string $part, string $by, string $kind, int $n, ?string $sub = null): callable
    {
        return function (array $ir, $v) use ($part, $by, $kind, $n, $sub) {
            $list = array_values(($sub === null ? $ir[$part] : ($ir[$part][$sub] ?? null)) ?? []);
            $at = array_keys(array_filter($list, fn ($x) => ($x[$by] ?? null) === $kind))[$n] ?? count($list);
            array_splice($list, $at, 1, $v === null ? [] : [$v]);
            $sub === null ? $ir[$part] = $list : $ir[$part][$sub] = $list;

            return $ir;
        };
    }
}
