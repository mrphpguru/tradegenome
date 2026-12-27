<?php

namespace App\Domain\AutoTrade\Services;

use App\Domain\AutoTrade\Models\AutoTradeChange;
use App\Domain\AutoTrade\Models\AutoTradeSetting;
use App\Domain\AutoTrade\Support\BuilderRuleCatalog;
use App\Domain\AutoTrade\Support\RuleCatalog;
use App\Domain\AutoTrade\Support\SentinelStrategyCatalog;

/**
 * The settings in force for one user (read-only): account limits, the Default rules, each strategy's rules (its own
 * where set, Default otherwise) and each strategy × market × wallet mode. What the panel shows and Sentinel reads.
 */
final class AutoTradeSettings
{
    public function __construct(private readonly SentinelStrategyCatalog $catalog, private readonly BuilderRuleCatalog $builder) {}

    public function effective(int $userId): array
    {
        $stored = [];
        foreach (AutoTradeSetting::query()->where('user_id', $userId)->get() as $row) {
            $stored[$row->scope][$row->key] = $row->value;
        }

        $account = [];
        foreach (RuleCatalog::account() as $key => $def) {
            $account[$key] = $stored[RuleCatalog::SCOPE_ACCOUNT][$key] ?? $def['default'];
        }
        $default = [];
        foreach (RuleCatalog::rules() as $key => $def) {
            $default[$key] = $stored[RuleCatalog::SCOPE_DEFAULT][$key] ?? $def['default'];
        }

        $strategies = [];
        foreach ($this->catalog->strategies() as $id => $s) {
            $own = $stored[RuleCatalog::strategyScope($id)] ?? [];
            $rules = [];
            foreach ($default as $key => $value) {
                $rules[$key] = ['value' => array_key_exists($key, $own) ? $own[$key] : $value, 'own' => array_key_exists($key, $own)];
            }
            $modes = [];
            $cells = [];
            foreach ($s['markets'] as $market => $label) {
                foreach (RuleCatalog::WALLETS as $wallet) {
                    $modes[$market][$wallet] = $stored[RuleCatalog::SCOPE_MODE][RuleCatalog::modeKey($id, $market, $wallet)] ?? RuleCatalog::DEFAULT_MODE;
                    $mine = $stored[RuleCatalog::cellScope($id, $market, $wallet)] ?? [];
                    $cellRules = [];
                    foreach ($rules as $key => $r) {
                        $cellRules[$key] = array_key_exists($key, $mine)
                            ? ['value' => $mine[$key], 'from' => 'cell']
                            : ['value' => $r['value'], 'from' => $r['own'] ? 'strategy' : 'default'];
                    }
                    foreach (RuleCatalog::sizeRules() as $key => $def) {
                        $cellRules[$key] = array_key_exists($key, $mine)
                            ? ['value' => $mine[$key], 'from' => 'cell'] : ['value' => $def['default'], 'from' => 'default'];
                    }
                    $cells[$market][$wallet] = $cellRules;
                }
            }
            $strategies[$id] = $s + ['rules' => $rules, 'modes' => $modes, 'cells' => $cells];
        }

        $builder = [];
        foreach ($this->builder->rules() as $id => $r) {
            foreach (array_keys($r['markets']) as $market) {
                $r['modes'][$market][BuilderRuleCatalog::WALLET] = $stored[RuleCatalog::SCOPE_MODE][RuleCatalog::modeKey($id, $market, BuilderRuleCatalog::WALLET)] ?? RuleCatalog::DEFAULT_MODE;
            }
            $builder[$id] = $r;
        }

        return [
            'account' => $account,
            'default' => $default,
            'strategies' => $strategies,
            'builder_rules' => $builder,
            'version' => (int) AutoTradeChange::query()->where('user_id', $userId)->where('status', AutoTradeChange::APPLIED)->max('id'),
        ];
    }

    /** The value in force for one key of one scope (a strategy's own rule, else Default; a mode, else Paper). */
    public function current(int $userId, string $scope, string $key): mixed
    {
        $row = AutoTradeSetting::query()->where(['user_id' => $userId, 'scope' => $scope, 'key' => $key])->first();
        if ($row !== null) {
            return $row->value;
        }
        if (str_starts_with($scope, RuleCatalog::CELL_PREFIX)) {
            return isset(RuleCatalog::sizeRules()[$key])
                ? RuleCatalog::sizeRules()[$key]['default']
                : $this->current($userId, RuleCatalog::strategyScope(RuleCatalog::cellParts($scope)[0]), $key);
        }
        if (str_starts_with($scope, RuleCatalog::STRATEGY_PREFIX)) {
            return $this->current($userId, RuleCatalog::SCOPE_DEFAULT, $key);
        }

        return RuleCatalog::definition($scope, $key)['default'] ?? null;
    }

    /** For Sentinel: plain values only, and the safety facts that cannot be changed. */
    public function forSentinel(int $userId): array
    {
        $e = $this->effective($userId);
        foreach ($e['strategies'] as $id => $s) {
            $e['strategies'][$id]['rules'] = array_map(static fn (array $r) => $r['value'], $s['rules']);
            $e['strategies'][$id]['cells'] = array_map(static fn (array $w) => array_map(
                static fn (array $rules) => array_map(static fn (array $r) => $r['value'], $rules), $w), $s['cells']);
        }
        $e['locked_modes'] = RuleCatalog::LOCKED_MODES;
        $e['qty_ceiling'] = RuleCatalog::QTY_CEILING;
        $e['hash'] = hash('sha256', json_encode($e, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return $e;
    }
}
