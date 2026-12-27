<?php

namespace App\Livewire\Admin\Concerns;

use App\Domain\StrategyCompiler\Blocks\OptionCatalog;

/**
 * "Each leg on its own" in the builder's When-to-exit step (owner 26 Dec 2026, mockup 126; NSE and MCX). A scope is 'all',
 * 'sold', 'bought' or a leg's number. Reads position.leg_rules, legs[].exit and the older leg_stop; the first edit of an
 * old rule writes the new form, opening it changes nothing (its saved test stays valid).
 */
trait EditsLegRules
{
    /** The scope whose settings are unfolded. */
    public ?string $legOpen = null;  // 'saved': a saved rule just opened, so what it has is in view, not behind closed cards

    /** 'off', 'all' (one rule for every leg) or 'own' (by leg). */
    public static function legMode(array $ir): string
    {
        $pos = $ir['position'] ?? [];
        if (isset($pos['leg_rules']['all']) || isset($pos['leg_stop'])) {
            return 'all';
        }

        return isset($pos['leg_rules']) || array_filter($pos['legs'] ?? [], fn ($lg) => ! empty($lg['exit'])) !== [] ? 'own' : 'off';
    }

    public function setLegMode(string $mode): void
    {
        if (! in_array($mode, ['off', 'all', 'own'], true) || self::tradeOf($this->ir) === null || $mode === self::legMode($this->ir)) {
            return;
        }
        $legs = $this->ir['position']['legs'];
        $kept = null;  // what he set for a sold leg (else any leg) carries over between "same for all" and "by leg"
        foreach ([...array_filter($legs, fn ($lg) => $lg['side'] === 'sell'), ...$legs] as $lg) {
            $kept ??= OptionCatalog::legRule($this->ir['position'], $lg);
        }
        unset($this->ir['position']['leg_rules'], $this->ir['position']['leg_stop']);
        foreach ($legs as $i => $lg) {
            unset($this->ir['position']['legs'][$i]['exit']);
        }
        $this->legOpen = null;
        if ($mode === 'all') {
            $this->ir['position']['leg_rules'] = ['all' => $kept ?? $this->freshLegRule('sell')];
            $this->legOpen = 'all';
        } elseif ($mode === 'own') {
            $sold = in_array('sell', array_column($legs, 'side'), true);
            $bought = $sold ? ['then' => 'stay'] : ($kept ?? $this->freshLegRule('buy'));  // with a sold leg, a bought one protects it
            $rule = fn (array $lg) => in_array($lg['kind'], OptionCatalog::FUTURES, true) ? ['then' => 'stay'] : ($lg['side'] === 'sell' ? $kept ?? $this->freshLegRule('sell') : $bought);
            if (count($legs) > 2) {
                $this->ir['position']['leg_rules'] = ($sold ? ['sold' => $kept ?? $this->freshLegRule('sell')] : []) + ['bought' => $bought];
            } else {
                foreach ($legs as $i => $lg) {
                    $this->ir['position']['legs'][$i]['exit'] = $rule($lg);
                }
                $this->legOpen = '1';
            }
        }
        $this->normalize();
    }

    private function freshLegRule(string $side): array
    {
        return ['stop' => OptionCatalog::legExits()['defaults']['stop'][$side], 'then' => 'stay'];
    }

    /** The rule a scope shows: its own, or for a leg without one the rule it follows. */
    private function legRuleAt(string $scope): ?array
    {
        $pos = $this->ir['position'] ?? [];
        if (ctype_digit($scope)) {
            $lg = $pos['legs'][(int) $scope - 1] ?? null;

            return $lg === null ? null : (OptionCatalog::legRule($pos, $lg) ?? ['then' => 'stay']);
        }
        if ($scope === 'all' && isset($pos['leg_stop'])) {
            return OptionCatalog::legRule($pos, ['side' => 'sell', 'kind' => 'CE']);
        }

        return in_array($scope, ['all', 'sold', 'bought'], true) ? ($pos['leg_rules'][$scope] ?? ['then' => 'stay']) : null;
    }

    private function putLegRule(string $scope, array $r): void
    {
        if (! isset($r['stop']) && ! isset($r['trail']) || $r['then'] === 'close') {
            unset($r['again']);
        }
        if (ctype_digit($scope)) {
            $this->ir['position']['legs'][(int) $scope - 1]['exit'] = $r;
        } else {
            unset($this->ir['position']['leg_stop']);
            $this->ir['position']['leg_rules'][$scope] = $r;
        }
        $this->normalize();
    }

    /** One switch of a leg's settings: on with its usual number, or off. */
    public function toggleLeg(string $scope, string $row): void
    {
        $r = $this->legRuleAt($scope);
        if ($r === null || self::legMode($this->ir) === 'off' || ! in_array($row, ['stop', 'target', 'trail', 'at', 'again'], true)) {
            return;
        }
        if (isset($r[$row])) {
            unset($r[$row]);
        } else {
            $lib = OptionCatalog::legExits();
            $d = $lib['defaults'];
            $lg = ctype_digit($scope) ? $this->ir['position']['legs'][(int) $scope - 1] : ['side' => $scope === 'bought' ? 'buy' : 'sell', 'kind' => 'CE'];
            $future = in_array($lg['kind'], OptionCatalog::FUTURES, true);
            $r[$row] = match ($row) {
                'stop' => $d['stop'][$future ? 'future' : $lg['side']],
                'target', 'trail' => $future ? $d['future'] : $d[$row],
                'at' => $this->closeTime($d['close_minutes_before_end']),
                'again' => ['how' => 'first_price', 'times' => $lib['times']['default'], 'until' => $this->closeTime($d['again_minutes_before_end'])],
            };
        }
        $this->putLegRule($scope, $r);
    }

    /** One value of a leg's settings: "stop.value", "trail.unit", "at", "then", "again.how" … */
    public function setLeg(string $scope, string $field, mixed $value): void
    {
        $r = $this->legRuleAt($scope);
        [$row, $key] = explode('.', $field, 2) + [1 => null];
        if ($r === null || self::legMode($this->ir) === 'off' || ! is_scalar($value) || ($row !== 'then' && ! isset($r[$row]))) {
            return;
        }
        if ($key === null && in_array($row, ['at', 'then'], true)) {
            $r[$row] = (string) $value;
        } elseif (in_array($field, ['stop.value', 'target.value', 'trail.value'], true)) {
            $r[$row]['value'] = is_numeric($value) ? $value + 0 : 0;
        } elseif (in_array($field, ['stop.unit', 'target.unit', 'trail.unit', 'again.how', 'again.until'], true)) {
            $r[$row][$key] = (string) $value;
        } elseif (in_array($field, ['again.times', 'again.minutes'], true)) {
            $r[$row][$key] = (int) $value;
        } else {
            return;
        }
        if ($field === 'again.how') {
            unset($r['again']['minutes']);
            $r['again'] += $value === 'new_strike' ? ['minutes' => OptionCatalog::legExits()['minutes']['default']] : [];
        }
        $this->putLegRule($scope, $r);
    }

    /** "Same as the other sold legs", or a bought leg that stays to protect the sold ones. */
    public function resetLeg(string $scope, bool $keepOpen = false): void
    {
        if ($keepOpen) {
            $this->putLegRule($scope, ['then' => 'stay']);
        } elseif (ctype_digit($scope) && isset($this->ir['position']['legs'][(int) $scope - 1])) {
            unset($this->ir['position']['legs'][(int) $scope - 1]['exit']);
            $this->normalize();
        }
    }

    private function normalizeLegRules(): void
    {
        $pos = &$this->ir['position'];
        $sides = array_column(array_filter($pos['legs'], fn ($lg) => ! in_array($lg['kind'] ?? null, OptionCatalog::FUTURES, true)), 'side');
        if ($sides === []) {
            unset($pos['leg_rules'], $pos['leg_stop']);
        }
        foreach (['sold' => 'sell', 'bought' => 'buy'] as $k => $side) {
            if (! in_array($side, $sides, true)) {
                unset($pos['leg_rules'][$k]);
            }
        }
        if (($pos['leg_rules'] ?? null) === []) {
            unset($pos['leg_rules']);
        }
    }

    /**
     * What the step has to say about the legs: rows (scope, name, rule, words), and where the whole trade's ₹ limit closes
     * everything before a leg's own stop. `above`: only when the leg opened above that price.
     *
     * @return array{mode: string, groups: list<array<string, mixed>>, legs: list<array<string, mixed>>, limit: ?array{leg: string, stop: string, above: ?float}}
     */
    private function legRulesView(): array
    {
        $pos = $this->ir['position'] ?? [];
        $legs = array_values($pos['legs'] ?? []);
        $mode = self::legMode($this->ir);
        $isFut = fn (array $lg) => in_array($lg['kind'] ?? null, OptionCatalog::FUTURES, true);
        $words = fn (?array $r) => self::legRuleShort($r ?? ['then' => 'stay'], count($legs) > 1);
        $rows = [];
        foreach ($legs as $i => $lg) {
            $rule = OptionCatalog::legRule($pos, $lg);
            $guards = ! $isFut($lg) && $lg['side'] === 'buy' && array_filter($legs, fn ($o) => $o['side'] === 'sell' && $o['kind'] === $lg['kind']) !== [];
            $closes = $rule !== null && array_intersect(['stop', 'trail', 'target', 'at'], array_keys($rule)) !== []
                && ($rule['then'] !== 'close' || isset($rule['target']) || isset($rule['at']));
            $rows[] = ['scope' => (string) ($i + 1), 'name' => 'Leg '.($i + 1).' · '.ucfirst(OptionCatalog::legName($lg)), 'side' => $lg['side'], 'future' => $isFut($lg),
                'where' => ($isFut($lg) ? '' : OptionCatalog::strikeShort((array) ($lg['strike'] ?? [])).' · ').str_replace("'s expiry", '', OptionCatalog::expiryWords((array) ($lg['expiry'] ?? []))),
                'own' => ! empty($lg['exit']), 'rule' => $rule ?? ['then' => 'stay'], 'words' => $words($rule), 'unguards' => $guards && $closes,
                'what' => preg_replace('/^(sell|buy) /', '', OptionCatalog::legName($lg))];
        }
        $groups = [];
        foreach (['sold' => ['sell', 'Sold legs'], 'bought' => ['buy', 'Bought legs']] as $k => [$side, $name]) {
            $of = array_filter($legs, fn ($lg) => ! $isFut($lg) && $lg['side'] === $side);
            $follow = array_filter($of, fn ($lg) => empty($lg['exit']));
            if ($mode === 'own' && count($legs) > 2 && $of !== []) {
                $groups[] = ['scope' => $k, 'name' => $name.' · '.count($follow).' of '.count($of), 'side' => $side, 'future' => false,
                    'rule' => $pos['leg_rules'][$k] ?? ['then' => 'stay'], 'words' => $words($pos['leg_rules'][$k] ?? null)];
            }
        }

        return ['mode' => $mode, 'groups' => $groups, 'legs' => $rows, 'all' => $this->legRuleAt('all') ?? ['then' => 'stay'], 'limit' => $this->limitBeforeLegStop($legs, $rows),
            'at' => $mode === 'off' ? null : $this->closeTime(OptionCatalog::legExits()['defaults']['close_minutes_before_end'])];
    }

    /** "Stop 50% · others to cost · enter again once": a row's one line; the story on top has the full sentence. */
    private static function legRuleShort(array $r, bool $others): string
    {
        $out = [];
        foreach (['stop' => 'Stop', 'target' => 'Target', 'trail' => 'Trail'] as $k => $w) {
            if (isset($r[$k])) {
                $out[] = $w.' '.OptionCatalog::amountWords($r[$k]);
            }
        }
        if (isset($r['at'])) {
            $out[] = 'Closes at '.$r['at'].' IST';
        }
        if ($out === []) {
            return 'No stop · stays until the whole trade closes';
        }
        if ($others && (isset($r['stop']) || isset($r['trail'])) && $r['then'] !== 'stay') {
            $out[] = $r['then'] === 'close' ? 'closes the others too' : 'others to cost';
        }
        if (isset($r['again'])) {
            $out[] = 'enter again '.($r['again']['times'] === 1 ? 'once' : 'up to '.$r['again']['times'].' times');
        }

        return implode(' · ', $out);
    }

    private function limitBeforeLegStop(array $legs, array $rows): ?array
    {
        $j = array_search('loss_inr', array_column($this->ir['position']['exits'] ?? [], 'kind'), true);
        $u = OptionCatalog::underlying((string) ($this->ir['position']['underlying'] ?? ''));
        if ($j === false || $u === null || $legs === [] || self::legMode($this->ir) === 'off') {
            return null;
        }
        $limit = (float) ($this->ir['position']['exits'][$j]['value'] ?? 0);
        $lot = (float) OptionCatalog::size($u, $this->ir['position']['size'] ?? null)['per_point'];
        $worst = null;
        foreach ($rows as $i => $row) {
            $x = $row['rule']['stop'] ?? null;
            if ($x === null || ! is_numeric($x['value']) || $x['value'] <= 0) {
                continue;
            }
            $qty = $lot * (int) ($legs[$i]['lots'] ?? 1);
            $loss = match ($x['unit']) {
                'inr' => (float) $x['value'], 'pts' => $x['value'] * $qty, default => null,
            };
            $above = $loss === null ? $limit / ($qty * $x['value'] / 100) : null;
            if ($loss !== null && $loss <= $limit) {
                continue;
            }
            if ($worst === null || ($above ?? 0) < ($worst['above'] ?? 0)) {
                $worst = ['leg' => 'leg '.$row['scope'].' ('.OptionCatalog::legName($legs[$i]).')', 'stop' => OptionCatalog::amountWords($x), 'above' => $above, 'side' => $row['side']];
            }
        }

        return $worst;
    }
}
