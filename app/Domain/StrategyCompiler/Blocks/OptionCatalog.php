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
    public const KINDS = ['CE', 'PE', 'FUT', 'signal', 'signal_opposite'];

    public const MAX_LEGS = 8;

    public const EXITS = ['loss_inr', 'profit_inr', 'loss_pct_of_premium', 'profit_pct_of_premium'];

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
            if (($lg['kind'] ?? null) === 'FUT') {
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
                if (! is_int($ref) || $ref < 1 || $ref >= $i || (($legs[$ref - 1]['kind'] ?? null) === 'FUT')) {
                    $out[] = "leg {$i}: 'points from leg' must name an earlier option leg";
                }
            }
        }
        foreach (array_values((array) ($position['exits'] ?? [])) as $j => $x) {
            if (! in_array($x['kind'] ?? null, self::EXITS, true) || ! is_numeric($x['value'] ?? null) || (float) $x['value'] <= 0) {
                $out[] = 'exit '.($j + 1).': kind must be one of '.implode(', ', self::EXITS).' with a value above 0';
            }
        }
        if (count((array) ($position['exits'] ?? [])) > 4) {
            $out[] = 'at most 4 position exits';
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
            'signal_opposite' => 'put on an up signal, call on a down signal'][$kind] ?? $kind;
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

        return 'Trade '.($u['name'] ?? ($position['underlying'] ?? '')).' options ('.implode('; ', $legs).').'.($px !== '' ? ' '.$px : '');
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

        return array_map(fn ($x) => match ($x['kind'] ?? '') {
            'loss_inr' => 'Out when the whole position loses ₹'.self::num($x['value']),
            'profit_inr' => 'Out when the whole position makes ₹'.self::num($x['value']),
            'loss_pct_of_premium' => 'Out when the loss reaches '.self::num($x['value']).'% of the premium',
            'profit_pct_of_premium' => 'Out when the profit reaches '.self::num($x['value']).'% of the premium',
            default => (string) ($x['kind'] ?? ''),
        }, array_values((array) ($position['exits'] ?? [])));
    }
}
