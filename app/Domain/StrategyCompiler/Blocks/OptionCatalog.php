<?php

namespace App\Domain\StrategyCompiler\Blocks;

/**
 * THE option libraries for Laravel (SC-1 R19 library first, owner 20 Dec 2026; multi-leg plan, mockup 119):
 * underlyings (config/option_underlyings.json), strike / expiry / roll rules (config/option_rules.json) and position
 * templates (config/positions.json). The builder's choices, the checks on a rule's `position` and its plain words.
 * Laravel never prices an option here: Sentinel's bots/tradegenome_sentinel/options/ does (one calculator per rule).
 * Python's options/catalog.errors / words give the same answers (cross-language test).
 */
class OptionCatalog
{
    public const KINDS = ['CE', 'PE', 'FUT', 'signal', 'signal_opposite', 'signal_future'];

    /** signal_future: a future bought on an up signal, sold on a down one (MCX futures, owner 22 Dec 2026). */
    public const FUTURES = ['FUT', 'signal_future'];

    public const MAX_LEGS = 8;

    public const MONEY_EXITS = ['loss_inr', 'profit_inr', 'loss_pct_of_premium', 'profit_pct_of_premium', 'lock_inr', 'lock_pct_of_premium'];

    /**
     * Option legs held over days: nothing on the clock closes them, so they stay to N trading days before the expiry or to the
     * expiry itself, one trade per expiry (Sentinel ir_eval.held_position).
     */
    public static function held(array $ir): bool
    {
        return ($ir['position']['instrument'] ?? null) === 'options' && array_filter($ir['position']['legs'] ?? [], fn ($l) => ! empty($l['expiry'])) !== []
            && array_filter($ir['exit'] ?? [], fn ($b) => in_array($b['block'] ?? null, ['time_exit', 'time_in_trade', 'signal_flip'], true)) === [];
    }

    public const HALF_EXITS = ['half_inr', 'half_pct_of_premium'];

    /** Step 4 "When to exit" (owner 21 Dec 2026); Sentinel options/catalog.py EXITS is the same list. */
    public const EXITS = [...self::MONEY_EXITS, ...self::HALF_EXITS, 'before_expiry_days'];

    public const MAX_EXITS = 8;

    private static array $files = [];

    private static function file(string $name): array
    {
        return self::$files[$name] ??= json_decode((string) file_get_contents(base_path("config/{$name}.json")), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return list<array<string, mixed>> */
    public static function underlyings(bool $builtOnly = true): array
    {
        return array_values(array_filter(self::file('option_underlyings')['underlyings'], fn ($u) => ! $builtOnly || $u['status'] === 'built'));
    }

    public static function underlying(string $id): ?array
    {
        foreach (self::file('option_underlyings')['underlyings'] as $u) {
            if ($u['id'] === $id) {
                return $u;
            }
        }

        return null;
    }

    /**
     * A contract size of the underlying (owner 22 Dec 2026, MCX: "price is same for mini and main, only lot size differs"):
     * {id, name, lot_words, per_point}; none named = the main contract. Python options/catalog.size is the same.
     */
    public static function size(array $u, ?string $sid): array
    {
        $sizes = $u['sizes'] ?? [['id' => $u['id'], 'name' => $u['name'], 'lot_words' => '', 'per_point' => $u['lot_default']]];
        foreach ($sid !== null ? $sizes : [] as $z) {
            if ($z['id'] === $sid) {
                return $z;
            }
        }

        return $sizes[0];
    }

    /** An expiry rule the underlying lists, else its first kind (MCX lists monthly only: a template's "this week" becomes "this month"). */
    public static function fitExpiry(array $u, array $ex): array
    {
        return in_array($ex['rule'] ?? null, $u['expiry_kinds'], true) ? $ex : ['rule' => $u['expiry_kinds'][0], 'n' => 0];
    }

    /**
     * The expiry days a rule may name on this market, weekly first where one exists: MCX and BANKNIFTY options expire monthly only
     * (owner 27 Dec 2026: "Mcx does not have weekly expiry").
     *
     * @return list<string>
     */
    public static function expiryDays(?string $market): array
    {
        $u = self::underlyingOfMarket($market);

        return array_values(array_intersect(['week', 'month'], $u['expiry_kinds'] ?? ['week', 'month']));
    }

    public static function underlyingOfMarket(?string $market): ?array
    {
        foreach (self::underlyings() as $u) {
            if ($u['market'] === $market) {
                return $u;
            }
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    public static function rules(string $group, bool $builtOnly = true): array
    {
        return array_values(array_filter(self::file('option_rules')[$group], fn ($r) => ! $builtOnly || $r['status'] === 'built'));
    }

    public static function rule(string $group, string $id): ?array
    {
        foreach (self::file('option_rules')[$group] as $r) {
            if ($r['id'] === $id) {
                return $r;
            }
        }

        return null;
    }

    /** @return list<array<string, mixed>> */
    public static function templates(): array
    {
        return self::file('positions')['templates'];
    }

    public static function template(string $id): ?array
    {
        foreach (self::templates() as $t) {
            if ($t['id'] === $id) {
                return $t;
            }
        }

        return null;
    }

    private static function numOk(array $spec, mixed $v): bool
    {
        if (is_bool($v) || ! is_int($v) && ! is_float($v)) {
            return false;
        }
        if ($spec['type'] === 'int' && (int) $v != $v) {
            return false;
        }

        return $v >= $spec['min'] && $v <= $spec['max'];
    }

    public static function tradesChart(?array $position): bool
    {
        return $position === null || $position === [] || ($position['instrument'] ?? 'chart') === 'chart';
    }

    /** @return list<string> what is wrong with a rule's position (empty = valid; a rule trading its chart is valid) */
    public static function errors(?array $position, ?string $market = null): array
    {
        if (self::tradesChart($position)) {
            return [];
        }
        if (($position['instrument'] ?? null) !== 'options') {
            return ["instrument '".($position['instrument'] ?? '')."' is not chart or options"];
        }
        $out = [];
        $u = self::underlying((string) ($position['underlying'] ?? ''));
        if ($u === null || $u['status'] !== 'built') {
            $out[] = "underlying '".($position['underlying'] ?? '')."' is not a built underlying";
        } elseif ($market !== null && $u['market'] !== $market) {
            $out[] = "underlying {$u['id']} does not belong to market {$market}";
        }
        $sid = $position['size'] ?? null;
        if ($sid !== null && $u !== null && ! in_array($sid, array_column($u['sizes'] ?? [], 'id'), true)) {
            $out[] = "size '{$sid}' is not a contract size of {$u['name']}";
        } elseif ($sid !== null && $u !== null && ! (self::size($u, $sid)['options'] ?? true)
            && array_filter((array) ($position['legs'] ?? []), fn ($lg) => ! in_array($lg['kind'] ?? null, self::FUTURES, true)) !== []) {
            $out[] = self::size($u, $sid)['name'].' has no options on the exchange: futures legs only';
        }
        $legs = array_values((array) ($position['legs'] ?? []));
        if (count($legs) < 1 || count($legs) > self::MAX_LEGS) {
            $out[] = 'a position needs 1 to '.self::MAX_LEGS.' legs';
        }
        foreach ($legs as $j => $lg) {
            $i = $j + 1;
            if (! in_array($lg['side'] ?? null, ['buy', 'sell'], true)) {
                $out[] = "leg {$i}: side must be buy or sell";
            }
            if (! in_array($lg['kind'] ?? null, self::KINDS, true)) {
                $out[] = "leg {$i}: kind must be one of ".implode(', ', self::KINDS);
            }
            $lots = $lg['lots'] ?? null;
            if (! is_int($lots) || $lots < 1 || $lots > 100) {
                $out[] = "leg {$i}: lots must be 1 to 100";
            }
            $ex = (array) ($lg['expiry'] ?? []);
            $er = self::rule('expiries', (string) ($ex['rule'] ?? ''));
            if ($er === null || $er['status'] !== 'built') {
                $out[] = "leg {$i}: expiry rule '".($ex['rule'] ?? '')."' is not in the library";
            } elseif (! self::numOk($er['param'], $ex[$er['param']['key']] ?? $er['param']['default'])) {
                $out[] = "leg {$i}: expiry {$er['param']['key']} out of range";
            } elseif ($u !== null && ! in_array($er['id'], $u['expiry_kinds'], true)) {
                $out[] = "leg {$i}: {$u['name']} has no ".strtolower($er['name']);
            }
            if (in_array($lg['kind'] ?? null, self::FUTURES, true)) {
                continue;
            }
            $st = (array) ($lg['strike'] ?? []);
            $sr = self::rule('strikes', (string) ($st['rule'] ?? ''));
            if ($sr === null || $sr['status'] !== 'built') {
                $out[] = "leg {$i}: strike rule '".($st['rule'] ?? '')."' is not in the library";

                continue;
            }
            foreach (array_filter([$sr['param'], $sr['extra'] ?? null]) as $spec) {
                if (! self::numOk($spec, $st[$spec['key']] ?? $spec['default'])) {
                    $out[] = "leg {$i}: strike {$spec['key']} out of range";
                }
            }
            if ($sr['id'] === 'from_leg') {
                $ref = $st['leg'] ?? 1;
                if (! is_int($ref) || $ref < 1 || $ref >= $i || in_array($legs[$ref - 1]['kind'] ?? null, self::FUTURES, true)) {
                    $out[] = "leg {$i}: 'points from leg' must name an earlier option leg";
                }
            }
        }
        $exits = array_values((array) ($position['exits'] ?? []));
        foreach ($exits as $j => $x) {
            $v = $x['value'] ?? null;
            $k = $x['kind'] ?? null;
            if (! in_array($k, self::EXITS, true) || ! (is_int($v) || is_float($v)) || (float) $v <= 0) {
                $out[] = 'exit '.($j + 1).': kind must be one of '.implode(', ', self::EXITS).' with a value above 0';

                continue;
            }
            if (str_starts_with($k, 'lock_')) {
                $keep = $x['keep'] ?? null;
                if (! (is_int($keep) || is_float($keep)) || $keep < 0 || $keep >= $v) {
                    $out[] = 'exit '.($j + 1).": lock in profit needs a 'never below' from 0 to under ".self::num($v);
                }
            }
            if ($k === 'before_expiry_days' && (! is_int($v) || $v > 30)) {
                $out[] = 'exit '.($j + 1).': days before expiry must be a whole number 1 to 30';
            }
            if (in_array($k, self::HALF_EXITS, true) && array_filter($legs, fn ($lg) => is_int($lg['lots'] ?? null) && $lg['lots'] < 2) !== []) {
                $out[] = 'exit '.($j + 1).': take half off needs 2 or more lots on every leg';
            }
        }
        $kinds = array_map(fn ($x) => $x['kind'] ?? null, $exits);
        if (count($kinds) !== count(array_unique($kinds))) {
            $out[] = 'each position exit kind at most once';
        }
        if (count($exits) > self::MAX_EXITS) {
            $out[] = 'at most '.self::MAX_EXITS.' position exits';
        }
        if (array_key_exists('leg_stop', $position)) {
            $ls = $position['leg_stop'];
            $p = is_array($ls) ? ($ls['pct'] ?? null) : null;
            if (! (is_int($p) || is_float($p)) || $p <= 0 || $p > 500 || ! is_bool($ls['others_to_cost'] ?? false)
                || array_diff(array_keys($ls), ['pct', 'others_to_cost']) !== []) {
                $out[] = 'leg_stop: pct must be above 0 and at most 500 (others_to_cost true or false)';
            } elseif (array_filter($legs, fn ($lg) => ! in_array($lg['kind'] ?? null, self::FUTURES, true)) === []) {
                $out[] = 'leg_stop: a stop on each leg needs an option leg';
            }
        }
        array_push($out, ...self::legRulesErrors($position, $legs));
        if (! in_array($position['prices'] ?? 'intraday', array_column(self::file('option_rules')['prices'], 'id'), true)) {
            $out[] = "prices '".($position['prices'] ?? '')."' is not intraday or daily_close";
        }
        $roll = self::rule('rolls', (string) (($position['roll'] ?? ['rule' => 'none'])['rule'] ?? ''));
        if ($roll === null || $roll['status'] !== 'built') {
            $out[] = "roll rule '".(($position['roll'] ?? [])['rule'] ?? '')."' is not built yet";
        }

        return $out;
    }

    /** @return array<string, mixed> config/option_rules.json › leg_exits: units, what the others do, ways to enter again, usual numbers */
    public static function legExits(): array
    {
        return self::file('option_rules')['leg_exits'];
    }

    /**
     * The rule a leg closes by on its own: its own `exit`, else the one of its group; futures legs only follow their own.
     * leg_stop (21 Dec 2026) reads as the same rule for every option leg. Python catalog.leg_rule is the same.
     */
    public static function legRule(array $position, array $lg): ?array
    {
        if (! empty($lg['exit'])) {
            return $lg['exit'];
        }
        if (in_array($lg['kind'] ?? null, self::FUTURES, true)) {
            return null;
        }
        $lr = (array) ($position['leg_rules'] ?? []);
        if ($lr !== []) {
            return $lr['all'] ?? $lr[($lg['side'] ?? null) === 'buy' ? 'bought' : 'sold'] ?? null;
        }
        $ls = (array) ($position['leg_stop'] ?? []);

        return ($ls['pct'] ?? 0) > 0 ? ['stop' => ['unit' => 'pct', 'value' => $ls['pct']], 'then' => ($ls['others_to_cost'] ?? false) ? 'to_cost' : 'stay'] : null;
    }

    /** @return list<string> */
    private static function legRuleErrors(string $name, mixed $r, bool $sold, bool $bought): array
    {
        $lib = self::legExits();
        if (! is_array($r) || array_diff(array_keys($r), ['stop', 'target', 'trail', 'at', 'then', 'again']) !== []
            || ! in_array($r['then'] ?? null, array_column($lib['then'], 'id'), true)) {
            return ["{$name}: a leg's own rule needs what the others do when it stops, and only known settings"];
        }
        $out = [];
        $units = array_column($lib['units'], 'max', 'id');
        $clock = fn ($v) => is_string($v) && preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/D', $v) === 1;
        foreach (['stop', 'target', 'trail'] as $k) {
            if (! array_key_exists($k, $r)) {
                continue;
            }
            $x = is_array($r[$k]) ? $r[$k] : [];
            $v = $x['value'] ?? null;
            $u = $x['unit'] ?? null;
            if (! is_string($u) || ! isset($units[$u]) || ! (is_int($v) || is_float($v)) || $v <= 0 || $v > $units[$u]) {
                $out[] = "{$name}: {$k} must be above 0 in %, points or ₹";
            } elseif ($u === 'pct' && $v >= 100 && ($k === 'target' ? $sold : ($bought && $k === 'stop'))) {
                $out[] = "{$name}: {$k} must be under 100%, a price cannot fall further than that";
            }
        }
        if (array_key_exists('at', $r) && ! $clock($r['at'])) {
            $out[] = "{$name}: the closing time must be a clock time";
        }
        if (array_key_exists('again', $r)) {
            $a = is_array($r['again']) ? $r['again'] : [];
            $ok = fn (string $k) => is_int($a[$k] ?? null) && $a[$k] >= $lib[$k]['min'] && $a[$k] <= $lib[$k]['max'];
            if (! in_array($a['how'] ?? null, array_column($lib['again'], 'id'), true) || ! $ok('times') || ! $clock($a['until'] ?? null)
                || ($a['how'] === 'new_strike' && ! $ok('minutes'))) {
                $out[] = "{$name}: entering again needs how, how many times a day and a last time";
            } elseif (! isset($r['stop']) && ! isset($r['trail'])) {
                $out[] = "{$name}: entering again needs a stop or a trailing stop";
            } elseif ($r['then'] === 'close') {
                $out[] = "{$name}: it cannot enter again when its stop closes the others too";
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function legRulesErrors(array $position, array $legs): array
    {
        $out = [];
        $opts = array_filter($legs, fn ($lg) => ! in_array($lg['kind'] ?? null, self::FUTURES, true));
        $sold = in_array('sell', array_column($opts, 'side'), true);
        if (($lr = $position['leg_rules'] ?? null) !== null) {
            $keys = is_array($lr) ? array_keys($lr) : [];
            if ($keys === [] || ($keys !== ['all'] && array_diff($keys, ['sold', 'bought']) !== [])) {
                $out[] = 'leg_rules: one rule for all, or one for the sold and one for the bought legs';
            } elseif (array_key_exists('leg_stop', $position)) {
                $out[] = 'leg_rules: leg_stop is the older form of the same setting, use one of them';
            } else {
                foreach (['all' => 'every leg', 'sold' => 'sold legs', 'bought' => 'bought legs'] as $k => $name) {
                    if (array_key_exists($k, $lr)) {
                        array_push($out, ...self::legRuleErrors($name, $lr[$k], $sold && $k !== 'bought', $k === 'bought'));
                    }
                }
            }
        }
        foreach ($legs as $j => $lg) {
            if (array_key_exists('exit', $lg)) {
                array_push($out, ...self::legRuleErrors('leg '.($j + 1), $lg['exit'], ($lg['side'] ?? null) === 'sell', ($lg['side'] ?? null) === 'buy'));
            }
        }

        return $out;
    }

    /** "stop at 50% against it, then the others stay open; enter again …": a leg's own rule in plain words. */
    public static function legRuleWords(array $r): string
    {
        $lib = self::legExits();
        $out = [];
        if (! empty($r['stop'])) {
            $out[] = 'stop at '.self::amountWords($r['stop']).' against it';
        }
        if (! empty($r['trail'])) {
            $out[] = 'stop trails '.self::amountWords($r['trail']).' behind its best price once in profit';
        }
        if ($out !== []) {
            $out[count($out) - 1] .= ', then '.array_column($lib['then'], 'words', 'id')[$r['then'] ?? 'stay'] ?? '?';
        }
        if (! empty($r['target'])) {
            $out[] = 'target at '.self::amountWords($r['target']).' your way';
        }
        if (! empty($r['at'])) {
            $out[] = "out at {$r['at']} IST";
        }
        if ($out === []) {
            return 'no stop, it stays until the whole trade closes';
        }
        if ($a = $r['again'] ?? null) {
            $out[] = str_replace('{m}', (string) ($a['minutes'] ?? ''), array_column($lib['again'], 'words', 'id')[$a['how'] ?? ''] ?? '?')
                .", at most {$a['times']} time".($a['times'] !== 1 ? 's' : '')." a day, not after {$a['until']} IST";
        }

        return implode('; ', $out);
    }

    /** "50%", "22.5 points", "₹900". */
    public static function amountWords(array $x): string
    {
        return str_replace('{v}', self::num($x['value'] ?? 0), array_column(self::legExits()['units'], 'words', 'id')[$x['unit'] ?? ''] ?? '{v}');
    }

    /** "ATM + 4": a strike rule in the space of a leg row; strikeWords has the full sentence. */
    public static function strikeShort(array $st): string
    {
        $sign = fn ($v) => ($v < 0 ? ' − ' : ' + ').self::num(abs($v));

        return match ($st['rule'] ?? '') {
            'atm' => 'ATM'.(($n = (int) ($st['n'] ?? 0)) === 0 ? '' : $sign($n)),
            'pct' => self::num(abs($st['pct'] ?? 2)).'% '.(($st['pct'] ?? 2) >= 0 ? 'above' : 'below'),
            'premium' => 'near ₹'.self::num($st['inr'] ?? 50),
            'delta' => 'delta '.self::num($st['delta'] ?? 0.3),
            'from_leg' => 'leg '.($st['leg'] ?? 1).$sign($st['points'] ?? 500).' pts',
            default => 'strike',
        };
    }

    /** "sell call": a leg's short name on the When-to-exit screen. */
    public static function legName(array $lg): string
    {
        $what = ['CE' => 'call', 'PE' => 'put', 'FUT' => 'future', 'signal' => 'option with the signal', 'signal_opposite' => 'option against the signal'];

        return ($lg['kind'] ?? '') === 'signal_future' ? 'future with the signal' : (($lg['side'] ?? 'buy') === 'buy' ? 'buy ' : 'sell ').($what[$lg['kind'] ?? ''] ?? 'leg');
    }

    private static function num(mixed $v): string
    {
        $f = (float) $v;

        return $f == (int) $f ? (string) (int) $f : rtrim(rtrim(sprintf('%.6F', $f), '0'), '.');
    }

    public static function strikeWords(array $st, string $kind): string
    {
        $sr = self::rule('strikes', (string) ($st['rule'] ?? ''));
        if ($sr === null) {
            return 'an unknown strike';
        }
        $follow = in_array($kind, ['signal', 'signal_opposite'], true);

        return match ($sr['id']) {
            'atm' => (function () use ($st, $follow) {
                $n = (int) ($st['n'] ?? 0);
                if ($n === 0) {
                    return 'the at-the-money strike';
                }
                $side = $follow ? ($n > 0 ? 'out of the money' : 'in the money') : ($n > 0 ? 'above' : 'below');

                return abs($n).' strike'.(abs($n) !== 1 ? 's' : '')." {$side} the at-the-money strike";
            })(),
            'pct' => 'the strike '.self::num(abs((float) ($st['pct'] ?? 2))).'% '.((float) ($st['pct'] ?? 2) >= 0 ? 'above' : 'below').' the price',
            'premium' => 'the strike whose premium is closest to ₹'.self::num($st['inr'] ?? 50),
            'delta' => 'the out-of-the-money strike nearest delta '.self::num($st['delta'] ?? 0.3).' (estimated)'
                .((int) ($st['multiple'] ?? 0) ? ', a multiple of '.(int) $st['multiple'] : ''),
            'from_leg' => self::num(abs((float) ($st['points'] ?? 500))).' points '
                .((float) ($st['points'] ?? 500) >= 0 ? 'further out of the money than' : 'nearer the money than').' leg '.($st['leg'] ?? 1)."'s strike",
            default => $sr['id'],
        };
    }

    public static function expiryWords(array $ex): string
    {
        $er = self::rule('expiries', (string) ($ex['rule'] ?? ''));
        if ($er === null) {
            return 'an unknown expiry';
        }
        $n = (int) ($ex['n'] ?? 0);

        return $er['words'][min($n, count($er['words']) - 1)];
    }

    public static function kindWords(string $kind): string
    {
        return ['CE' => 'call', 'PE' => 'put', 'FUT' => 'future', 'signal' => 'call on an up signal, put on a down signal',
            'signal_opposite' => 'put on an up signal, call on a down signal',
            'signal_future' => 'future, bought on an up signal and sold on a down signal'][$kind] ?? $kind;
    }

    public static function legWords(array $lg): string
    {
        $lots = (int) ($lg['lots'] ?? 1);
        $n = (($lg['side'] ?? 'buy') === 'buy' ? 'buy' : 'sell')." {$lots} lot".($lots !== 1 ? 's' : '').' of';
        $when = str_replace(' expiry', '', self::expiryWords((array) ($lg['expiry'] ?? [])));
        $kind = (string) ($lg['kind'] ?? '');
        if ($kind === 'FUT') {
            return "{$n} {$when} future";
        }
        if ($kind === 'signal_future') {
            return "{$lots} lot".($lots !== 1 ? 's' : '')." of {$when} future, bought on an up signal and sold on a down signal";
        }
        $at = self::strikeWords((array) ($lg['strike'] ?? []), $kind);
        if (in_array($kind, ['signal', 'signal_opposite'], true)) {
            return "{$n} {$when} option (".self::kindWords($kind).") at {$at}";
        }

        return "{$n} {$when} ".self::kindWords($kind)." at {$at}";
    }

    public static function words(?array $position): string
    {
        if (self::tradesChart($position)) {
            return '';
        }
        $u = self::underlying((string) ($position['underlying'] ?? ''));
        $legs = [];
        foreach (array_values((array) ($position['legs'] ?? [])) as $j => $lg) {
            $legs[] = 'leg '.($j + 1).': '.self::legWords((array) $lg);
        }

        $px = '';
        foreach (self::file('option_rules')['prices'] as $p) {
            $px = $p['id'] === ($position['prices'] ?? null) ? $p['words'] : $px;
        }

        $z = $u !== null && ($u['sizes'] ?? []) !== [] ? self::size($u, $position['size'] ?? null) : null;
        $what = $z !== null ? $z['name'].(($z['lot_words'] ?? '') !== '' ? ' ('.$z['lot_words'].' a lot)' : '') : ($u['name'] ?? ($position['underlying'] ?? ''));

        return 'Trade '.$what.' options ('.implode('; ', $legs).').'.($px !== '' ? ' '.$px : '');
    }

    /** @return list<string> "Out when the whole position loses ₹3,000." */
    /** @return list<array{id: string, name: string, words: string, about: string}> */
    public static function priceModes(): array
    {
        return self::file('option_rules')['prices'];
    }

    /** Option legs that keep their own type (CE / PE / FUT): the rule needs no direction from its steps (a straddle at a time). */
    public static function fixedLegs(?array $position): bool
    {
        $legs = (array) ($position['legs'] ?? []);

        return ($position['instrument'] ?? null) === 'options' && $legs !== []
            && array_filter($legs, fn ($lg) => ! in_array($lg['kind'] ?? null, ['CE', 'PE', 'FUT'], true)) === [];
    }

    public static function exitWords(?array $position): array
    {
        if (self::tradesChart($position)) {
            return [];
        }

        $out = array_map(fn ($x) => match ($x['kind'] ?? '') {
            'loss_inr' => 'Out when the whole position loses ₹'.self::num($x['value']),
            'profit_inr' => 'Out when the whole position makes ₹'.self::num($x['value']),
            'loss_pct_of_premium' => 'Out when the loss reaches '.self::num($x['value']).'% of the premium',
            'profit_pct_of_premium' => 'Out when the profit reaches '.self::num($x['value']).'% of the premium',
            'lock_inr' => 'Once the profit reaches ₹'.self::num($x['value']).', out if it falls back to ₹'.self::num($x['keep'] ?? 0),
            'lock_pct_of_premium' => 'Once the profit reaches '.self::num($x['value']).'% of the premium, out if it falls back to '.self::num($x['keep'] ?? 0).'%',
            'half_inr' => 'Take half the lots of every leg off at ₹'.self::num($x['value']).' profit',
            'half_pct_of_premium' => 'Take half the lots of every leg off at '.self::num($x['value']).'% of the premium',
            'before_expiry_days' => 'Out '.self::num($x['value']).' trading day(s) before the nearest expiry (first price that day)',
            default => (string) ($x['kind'] ?? ''),
        }, array_values((array) ($position['exits'] ?? [])));
        $ls = (array) ($position['leg_stop'] ?? []);
        if (($ls['pct'] ?? 0) > 0) {
            $out[] = 'Each option leg out when its price moves '.self::num($ls['pct']).'% against it'
                .(($ls['others_to_cost'] ?? false) ? '; then the legs still open are out back at their own price' : '');
        }
        foreach (['all' => 'Each option leg', 'sold' => 'Sold option legs', 'bought' => 'Bought option legs'] as $k => $name) {
            if (! empty($position['leg_rules'][$k])) {
                $out[] = $name.': '.self::legRuleWords($position['leg_rules'][$k]);
            }
        }
        foreach (array_values((array) ($position['legs'] ?? [])) as $j => $lg) {
            if (! empty($lg['exit'])) {
                $out[] = 'Leg '.($j + 1).' on its own: '.self::legRuleWords($lg['exit']);
            }
        }

        return $out;
    }
}
