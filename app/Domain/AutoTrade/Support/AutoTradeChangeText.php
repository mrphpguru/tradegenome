<?php

namespace App\Domain\AutoTrade\Support;

use App\Domain\AutoTrade\Models\AutoTradeChange;

/**
 * The words for a setting and a change (doc 98): one owner, used by the panel and by the Telegram line Sentinel sends
 * for a waiting riskier change, so both always say the same thing.
 */
final class AutoTradeChangeText
{
    private ?array $names = null;

    public function __construct(private readonly SentinelStrategyCatalog $catalog, private readonly BuilderRuleCatalog $builder) {}

    public function label(string $scope, string $key): string
    {
        if ($scope === RuleCatalog::SCOPE_MODE) {
            [$s, $m, $w] = array_pad(explode('|', $key), 3, '');
            $strategies = $this->names();

            return ($strategies[$s]['name'] ?? $s).' · '.($strategies[$s]['markets'][$m] ?? $m).' · '.$w;
        }
        $def = RuleCatalog::definition($scope, $key);
        $label = $def['log'] ?? $def['label'] ?? $key;
        if (str_starts_with($scope, RuleCatalog::CELL_PREFIX)) {
            [$s, $m, $w] = RuleCatalog::cellParts($scope);
            $strategies = $this->names();

            return ($strategies[$s]['name'] ?? $s).' · '.($strategies[$s]['markets'][$m] ?? $m).' · '.$w.' · '.$label;
        }
        if (str_starts_with($scope, RuleCatalog::STRATEGY_PREFIX)) {
            $id = substr($scope, strlen(RuleCatalog::STRATEGY_PREFIX));

            return ($this->names()[$id]['name'] ?? $id).' · '.$label;
        }

        return ($scope === RuleCatalog::SCOPE_DEFAULT ? 'Default · ' : '').$label;
    }

    public function value(string $scope, string $key, mixed $v): string
    {
        if ($v === null) {
            return '—';
        }
        $def = RuleCatalog::definition($scope, $key) ?? [];
        if ($scope === RuleCatalog::SCOPE_MODE && is_string($v) && isset(RuleCatalog::OLD_MODES[$v])) {
            return RuleCatalog::OLD_MODES[$v];
        }
        if (is_array($v)) {
            return implode(', ', array_map(static fn ($x) => $def['options'][$x] ?? $x, $v)) ?: 'none';
        }
        if (isset($def['options'][$v])) {
            return $def['options'][$v];
        }

        if (isset($def['zero']) && RuleCatalog::same($def, $v, '0')) {
            return $def['zero'];
        }

        return trim($v.' '.($def['unit'] ?? ''));
    }

    /** "Default · Risk per trade: 0.5 % of wallet → 0.75 % of wallet" */
    public function line(AutoTradeChange $c): string
    {
        $new = $this->value($c->scope, $c->key, $c->new_value);

        return $this->label($c->scope, $c->key).': '.$this->value($c->scope, $c->key, $c->old_value).' → '
            .($c->to_default ? 'Default ('.$new.')' : $new);
    }

    private function names(): array
    {
        return $this->names ??= $this->catalog->strategies() + $this->builder->rules();
    }
}
