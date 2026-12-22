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
        if (! in_array($position['prices'] ?? 'intraday', array_column(self::file('option_rules')['prices'], 'id'), true)) {
            $out[] = "prices '".($position['prices'] ?? '')."' is not intraday or daily_close";
        }
        $roll = self::rule('rolls', (string) (($position['roll'] ?? ['rule' => 'none'])['rule'] ?? ''));
        if ($roll === null || $roll['status'] !== 'built') {
            $out[] = "roll rule '".(($position['roll'] ?? [])['rule'] ?? '')."' is not built yet";
        }

        return $out;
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
            'before_expiry_days' => 'Out '.self::num($x['value']).' day(s) before the nearest expiry (first price that day)',
            default => (string) ($x['kind'] ?? ''),
        }, array_values((array) ($position['exits'] ?? [])));
        $ls = (array) ($position['leg_stop'] ?? []);
        if (($ls['pct'] ?? 0) > 0) {
            $out[] = 'Each option leg out when its price moves '.self::num($ls['pct']).'% against it'
                .(($ls['others_to_cost'] ?? false) ? '; then the legs still open are out back at their own price' : '');
        }

        return $out;
    }
}
