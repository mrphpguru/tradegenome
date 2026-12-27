<?php

namespace App\Domain\AutoTrade\Support;

use InvalidArgumentException;

/**
 * Every setting of the auto trade control panel (doc 98 §3, §4, §6): its default, its unit, its limits and which way is
 * riskier. One place: the panel, the change service and the Sentinel endpoint all read it.
 *
 * Types: number (a decimal kept as a string; `riskier` up | down), level (hard > soft > off; looser = riskier),
 * choice (`order` lists the options safest first; `rank` instead gives equally safe options the same number, a move
 * between them is neutral; without either a change is neutral, but moving to a value in `riskier_to` is riskier), set (a list; adding = riskier, removing = safer).
 * `ceiling` is the safety ceiling in code (doc 98 §6.1): no setting can pass it.
 */
final class RuleCatalog
{
    public const SCOPE_ACCOUNT = 'account';

    public const SCOPE_DEFAULT = 'default';

    public const SCOPE_MODE = 'mode';

    public const STRATEGY_PREFIX = 'strategy:';

    /** One strategy × market × wallet (owner 27 Nov 2026): any rule of its own, over the strategy's, over Default; and its size. */
    public const CELL_PREFIX = 'cell:';

    /**
     * Automation per strategy × market × wallet (owner 27 Nov 2026): Off, or On with how — One-click (you press Place +
     * PIN) or Auto (placed with no question). Alerts and the paper record are NOT set here: every live strategy keeps
     * recording and alerting exactly as before, whatever this says.
     */
    public const MODES = [
        'off' => 'Off',
        'one_click' => 'One-click',
        'auto' => 'Auto',
    ];

    /** Locked until the ladder (doc 98 §8) is built and a strategy has passed its holdout. */
    public const LOCKED_MODES = ['auto'];

    public const DEFAULT_MODE = 'off';

    /** Modes removed 27 Nov 2026 (owner: "remove Off, Paper, Alert, it creates confusion"; Auto with veto dropped): History only. */
    public const OLD_MODES = ['paper' => 'Paper (old)', 'alert' => 'Alert (old)', 'auto_veto' => 'Auto with veto (old)'];

    /**
     * Owner 30 Nov 2026: an automated strategy trades AS TESTED. These rules were not part of any strategy's test, so
     * Sentinel's auto job never filters with them (bots/tradegenome_sentinel/auto/gates.py AS_TESTED_OFF); the panel
     * shows them as "not used". The strategy's own tested window decides instead.
     */
    public const AS_TESTED_OFF = ['sessions', 'news_min', 'news_level', 'open_skip_min', 'close_skip_min', 'bias_level',
        'stop_atr_max', 'stop_atr_level', 'min_rr', 'rr_level'];

    /** How a strategy may enter to be automated (owner 30 Nov 2026: FVG's resting limit too, "make this strategy functional"). */
    public const AUTOMATABLE_ENTRIES = ['market', 'limit'];

    public const CRYPTO_LIMITS = 'Your limits · crypto';

    public const INDIA = 'NSE and MCX';

    public const GROUP_NOTES = [self::INDIA => 'NSE and MCX each have their own switch and limits below. 0 = not set: while one is not set, no real order goes out there.'];

    public const WALLETS = ['INR', 'USDT'];

    public const LEVELS = ['hard' => 'Hard', 'soft' => 'Soft', 'off' => 'Off'];

    /**
     * Max quantity per trade, per market and wallet: the code's ceiling (owner 27 Nov 2026, INR: gold 0.25, silver 1,
     * crude 2, natural gas 50; USDT: gold 0.05 from 26 Nov, silver 1, crude 0.5, natural gas 15 from 27 Nov). A market × wallet not listed cannot be
     * traded by Sentinel. Changing a ceiling is a code change with the owner's yes.
     */
    public const QTY_CEILING = [
        'xau' => ['INR' => '0.25', 'USDT' => '0.05'],
        'xag' => ['INR' => '1', 'USDT' => '1'],
        'cl' => ['INR' => '2', 'USDT' => '0.5'],
        'natgas' => ['INR' => '50', 'USDT' => '15'],
    ];

    /** Checks that are always hard and cannot be changed (doc 98 §3.3, §3.4, §3.6). */
    public const ALWAYS_ON = [
        'Engine version = the approved version, health light not red',
        'Data fresh (Feed Guard green, last bar ≤ 90 s, price ≤ 15 s)',
        'Spike: last 1M bar not wider than 3 × ATR(1M)',
        'SL on the loss side of the current price',
        'Minimum order size: skip, never raise the risk',
        'Margin: liquidation price beyond the SL by ≥ 1 R',
        'Wallet already holds this pair, or has an open order on it: no entry',
        'You traded this pair by hand in the last 15 min: no entry',
        'The same setup is never placed twice',
        'One idea, one risk (gold + silver together count once)',
    ];

    public static function account(): array
    {
        $rows = [
            'master' => ['group' => 'Master switch', 'label' => 'Master switch', 'type' => 'choice', 'default' => 'off',
                'options' => ['off' => 'OFF', 'dry' => 'DRY (logs; only your ▶ Place with PIN sends)', 'live' => 'LIVE'],
                // owner 30 Nov: DRY sends nothing by itself (only a Place you approve with your PIN), so OFF <-> DRY works at once; only a move to LIVE waits
                'rank' => ['off' => 0, 'dry' => 0, 'live' => 1]],
            'change_wait' => ['group' => 'When changes take effect', 'label' => 'A riskier change takes effect', 'type' => 'choice',
                'default' => 'next_0600', 'options' => ['next_0600' => 'Next 06:00 IST', '1h' => 'After 1 hour', 'now' => 'At once'],
                'order' => ['next_0600', '1h', 'now']],
            'max_risk_pct' => ['group' => self::CRYPTO_LIMITS, 'label' => 'Risk per trade, max', 'type' => 'number', 'unit' => '%',
                'default' => '1', 'min' => '0.05', 'ceiling' => '2', 'riskier' => 'up'],
            'max_open_risk_pct' => ['group' => self::CRYPTO_LIMITS, 'label' => 'Total open risk, max', 'type' => 'number', 'unit' => '%',
                'default' => '2', 'min' => '0.1', 'ceiling' => '5', 'riskier' => 'up'],
            'max_leverage' => ['group' => self::CRYPTO_LIMITS, 'label' => 'Leverage, max', 'type' => 'number', 'unit' => '×',
                'default' => '5', 'min' => '1', 'ceiling' => '20', 'riskier' => 'up'],
            'max_open_trades' => ['group' => self::CRYPTO_LIMITS, 'label' => 'Open Sentinel trades, max', 'type' => 'number', 'unit' => '',
                'default' => '3', 'min' => '1', 'ceiling' => '6', 'riskier' => 'up', 'integer' => true],
            'max_trades_day' => ['group' => self::CRYPTO_LIMITS, 'label' => 'Trades a day, all strategies, max', 'type' => 'number', 'unit' => '',
                'default' => '6', 'min' => '1', 'ceiling' => '20', 'riskier' => 'up', 'integer' => true],
            'daily_loss_floor_r' => ['group' => self::CRYPTO_LIMITS, 'label' => 'Daily loss stop, all trades', 'type' => 'number', 'unit' => 'R',
                'default' => '-5', 'min' => '-10', 'ceiling' => '-0.5', 'riskier' => 'down',
                'help' => 'Hand and Sentinel trades together; reached = no new Sentinel entries until 06:00 IST.'],
        ];
        $rows += self::indiaRows();
        foreach (self::QTY_CEILING as $market => $wallets) {
            foreach ($wallets as $wallet => $ceiling) {
                $rows['max_qty_'.$market.'_'.$wallet] = ['group' => self::CRYPTO_LIMITS, 'label' => 'Max quantity · '.strtoupper($market).' · '.$wallet,
                    'type' => 'number', 'unit' => '', 'default' => $ceiling, 'min' => '0', 'ceiling' => $ceiling, 'riskier' => 'up',
                    'market' => $market, 'wallet' => $wallet];
            }
        }

        return $rows;
    }

    /**
     * NSE and MCX (doc 115; owner 27 Dec 2026: this page controls everything, "Nsc and mcx seperatly"): each exchange has
     * its own switch and limits. 0 = he has not set it, so Sentinel refuses every real order there and the dry run uses
     * config/live_orders.json › proposed.
     */
    private static function indiaRows(): array
    {
        $orders = self::liveOrders();
        $rows = ['fo_broker' => ['group' => self::INDIA, 'label' => 'Broker for new trades', 'type' => 'choice', 'default' => $orders['broker']['default'],
            'options' => array_map('ucfirst', array_combine($orders['broker']['built'], $orders['broker']['built'])),
            'help' => 'An open trade stays with the broker it was opened at.']];
        $limits = [
            'risk_per_trade_inr' => ['Loss of one trade, max', '₹', '25000', 'All legs together, after charges.'],
            'day_loss_inr' => ['Loss in one day, max', '₹', '50000', 'What the day lost plus what a new trade may lose.'],
            'open_risk_inr' => ['Planned loss of all open trades, max', '₹', '50000', ''],
            'max_open_trades' => ['Open trades, max', '', '5', 'At the same time.'],
            'max_lots' => ['Lots a leg, max', '', '10', ''],
            'safety_stop_pct' => ['Safety stop at the exchange', '% above the fill', '300',
                'On every sold option, for the day the T40 or the internet is down (100 = double the price). Your rule\'s own exits come first.'],
        ];
        foreach (array_keys($orders['venues']) as $venue) {
            $group = strtoupper($venue);
            $rows['fo_'.$venue] = ['group' => $group, 'label' => 'Real orders', 'log' => 'Real orders on '.$group, 'type' => 'choice', 'default' => 'off',
                'options' => ['off' => 'Off', 'on' => 'On (each trade still needs your PIN)'], 'order' => ['off', 'on']];
            foreach ($limits as $name => [$label, $unit, $ceiling, $help]) {
                $rows['fo_'.$venue.'_'.$name] = ['group' => $group, 'label' => $label, 'log' => $group.' · '.$label, 'type' => 'number', 'unit' => $unit,
                    'default' => '0', 'min' => '0', 'ceiling' => $ceiling, 'riskier' => 'up', 'zero' => 'Not set', 'integer' => true,
                    'help' => trim($help.' Dry run until set: '.number_format($orders['limits'][$name]['proposed']).'.')];
            }
        }

        return $rows;
    }

    /**
     * The limits of one exchange group (NSE, MCX) still at 0, by their label; a waiting change counts as set.
     *
     * @param  array<string, mixed>  $account  the values in force
     * @param  array<string, mixed>  $waiting  key => value of the waiting account changes
     * @return list<string>
     */
    public static function missing(string $group, array $account, array $waiting = []): array
    {
        $out = [];
        foreach (self::account() as $key => $def) {
            if ($def['group'] === $group && isset($def['zero']) && self::same($def, $waiting[$key] ?? $account[$key] ?? '0', '0')) {
                $out[] = $def['label'];
            }
        }

        return $out;
    }

    private static function liveOrders(): array
    {
        static $doc = null;

        return $doc ??= json_decode((string) file_get_contents(base_path('config/live_orders.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    public static function rules(): array
    {
        $level = static fn (string $default) => ['type' => 'level', 'default' => $default];

        return [
            // Risk and counts (doc 98 §3.5)
            'risk_pct' => ['group' => 'Risk', 'label' => 'Risk per trade', 'type' => 'number', 'unit' => '% of wallet',
                'default' => '0.5', 'min' => '0.05', 'ceiling' => '2', 'riskier' => 'up', 'account_max' => 'max_risk_pct'],
            'daily_loss_r' => ['group' => 'Risk', 'label' => 'Daily loss stop, this strategy', 'type' => 'number', 'unit' => 'R',
                'default' => '-3', 'min' => '-10', 'ceiling' => '-0.5', 'riskier' => 'down'],
            'max_trades_day' => ['group' => 'Risk', 'label' => 'Trades a day, max', 'type' => 'number', 'unit' => '',
                'default' => '3', 'min' => '1', 'ceiling' => '20', 'riskier' => 'up', 'integer' => true],
            'loss_streak' => ['group' => 'Risk', 'label' => 'Losses in a row: 15-min cool-off after 2, half risk after 3'] + $level('hard'),
            'weekly_brake_r' => ['group' => 'Risk', 'label' => 'Weekly brake: half risk after', 'type' => 'number', 'unit' => 'R',
                'default' => '-6', 'min' => '-20', 'ceiling' => '-1', 'riskier' => 'down'],
            // Price at the moment of placing (§3.4)
            'chase_r' => ['group' => 'Entry', 'label' => 'Chasing: skip if price is past the entry by', 'type' => 'number', 'unit' => 'R',
                'default' => '0.3', 'min' => '0', 'ceiling' => '1', 'riskier' => 'up', 'level_key' => 'chase_level'],
            'chase_level' => ['group' => 'Entry', 'label' => 'Chasing check', 'hidden' => true] + $level('hard'),
            'min_rr' => ['group' => 'Entry', 'label' => 'Reward : risk, at least', 'type' => 'number', 'unit' => ': 1',
                'default' => '1.5', 'min' => '0', 'ceiling' => '10', 'riskier' => 'down', 'level_key' => 'rr_level'],
            'rr_level' => ['group' => 'Entry', 'label' => 'Reward : risk check', 'hidden' => true] + $level('hard'),
            'entry_order' => ['group' => 'Entry', 'label' => 'Entry order', 'type' => 'choice', 'default' => 'market',
                'options' => ['ioc_limit' => 'Limit: fill now up to the slippage cap, else cancel', 'market' => 'Market'],
                'order' => ['ioc_limit', 'market']],  // owner 27 Nov: Market by default; market has no price cap
            'slippage_r' => ['group' => 'Entry', 'label' => 'Entry may fill worse than planned by at most', 'type' => 'number', 'unit' => 'R',
                'default' => '0.1', 'min' => '0', 'ceiling' => '0.5', 'riskier' => 'up'],
            'spread_r' => ['group' => 'Entry', 'label' => 'Spread, at most', 'type' => 'number', 'unit' => 'R',
                'default' => '0.1', 'min' => '0', 'ceiling' => '0.5', 'riskier' => 'up'],
            'stop_atr_max' => ['group' => 'Entry', 'label' => 'Stop wider than N × ATR(15M)', 'type' => 'number', 'unit' => '× ATR',
                'default' => '3', 'min' => '0.5', 'ceiling' => '10', 'riskier' => 'up', 'level_key' => 'stop_atr_level'],
            'stop_atr_level' => ['group' => 'Entry', 'label' => 'Stop width check', 'hidden' => true] + $level('soft'),
            'bias_level' => ['group' => 'Entry', 'label' => 'Against the 15M / 1H bias'] + $level('soft'),
            // Time (§3.2)
            'sessions' => ['group' => 'Time', 'label' => 'Sessions allowed', 'type' => 'set', 'default' => ['asia', 'london', 'new_york'],
                'options' => ['asia' => 'Asia', 'london' => 'London', 'new_york' => 'New York']],
            'news_min' => ['group' => 'Time', 'label' => 'No entry around tier-1 news, ±', 'type' => 'number', 'unit' => 'min',
                'default' => '30', 'min' => '0', 'ceiling' => '240', 'riskier' => 'down', 'integer' => true, 'level_key' => 'news_level'],
            'news_level' => ['group' => 'Time', 'label' => 'News check', 'hidden' => true] + $level('hard'),
            'open_skip_min' => ['group' => 'Time', 'label' => 'No entry in the first minutes after the open', 'type' => 'number', 'unit' => 'min',
                'default' => '15', 'min' => '0', 'ceiling' => '240', 'riskier' => 'down', 'integer' => true],
            'close_skip_min' => ['group' => 'Time', 'label' => 'No entry in the last minutes before a break, close or weekend', 'type' => 'number',
                'unit' => 'min', 'default' => '30', 'min' => '0', 'ceiling' => '240', 'riskier' => 'down', 'integer' => true],
            // How a trade is run (§4.1)
            'sl_mode' => ['group' => 'Running the trade', 'label' => 'Stop loss', 'type' => 'choice', 'default' => 'rule',
                'options' => ['rule' => 'The strategy\'s rule', 'structure' => 'Structure']],
            'target_r' => ['group' => 'Running the trade', 'label' => 'Target (0 = none)', 'type' => 'number', 'unit' => 'R',
                'default' => '2', 'min' => '0', 'ceiling' => '20'],
            'book_half' => ['group' => 'Running the trade', 'label' => 'Book half at the target', 'type' => 'choice', 'default' => 'yes',
                'options' => ['yes' => 'Yes', 'no' => 'No']],
            'trail' => ['group' => 'Running the trade', 'label' => 'Trail', 'type' => 'choice', 'default' => 'b',
                'options' => ['a' => 'A · rule', 'b' => 'B · R-steps', 'c' => 'C · 15M candle', 'd' => 'D · 1 R behind best', 'none' => 'None'],
                'riskier_to' => ['none']],
            'time_stop_min' => ['group' => 'Running the trade', 'label' => 'Time stop: exit after (0 = off)', 'type' => 'number', 'unit' => 'min',
                'default' => '90', 'min' => '0', 'ceiling' => '10080', 'integer' => true],
            'time_stop_r' => ['group' => 'Running the trade', 'label' => '… unless the trade is at least', 'type' => 'number', 'unit' => 'R',
                'default' => '0.5', 'min' => '0', 'ceiling' => '10'],
            'news_action' => ['group' => 'Running the trade', 'label' => 'Before tier-1 news', 'type' => 'choice', 'default' => 'sl_entry',
                'options' => ['exit' => 'Exit', 'sl_entry' => 'SL to entry', 'hold' => 'Hold'], 'order' => ['exit', 'sl_entry', 'hold']],
            'break_action' => ['group' => 'Running the trade', 'label' => 'Before the daily break / weekend', 'type' => 'choice', 'default' => 'hold',
                'options' => ['exit' => 'Exit', 'hold' => 'Hold'], 'order' => ['exit', 'hold']],
        ];
    }

    /**
     * A cell's size (cell scope only; every other rule can also be set on a cell). Not set = risk-based with the risk
     * per trade the cell inherits.
     */
    public static function sizeRules(): array
    {
        return [
            'size_method' => ['group' => 'Size', 'label' => 'How the quantity is set', 'type' => 'choice', 'default' => 'risk',
                'options' => ['risk' => 'Risk-based: the quantity follows the SL', 'fixed_capped' => 'Fixed, reduced when the SL is far',
                    'fixed' => 'Fixed quantity'],
                'order' => ['risk', 'fixed_capped', 'fixed']],
            'size_qty' => ['group' => 'Size', 'label' => 'Quantity (fixed methods)', 'type' => 'number', 'unit' => '',
                'default' => '0', 'min' => '0', 'ceiling' => '1000000', 'riskier' => 'up', 'hide_ceiling' => true],
            'risk_by' => ['group' => 'Size', 'label' => 'Risk per trade as', 'type' => 'choice', 'default' => 'pct',
                'options' => ['pct' => '% of the wallet', 'money' => 'A fixed amount']],
            'risk_money' => ['group' => 'Size', 'label' => 'Risk per trade, fixed amount', 'type' => 'number', 'unit' => 'in the wallet\'s currency',
                'default' => '0', 'min' => '0', 'ceiling' => '1000000', 'riskier' => 'up', 'hide_ceiling' => true],
        ];
    }

    public static function cellScope(string $strategy, string $market, string $wallet): string
    {
        return self::CELL_PREFIX.self::modeKey($strategy, $market, $wallet);
    }

    /** @return array{0: string, 1: string, 2: string} strategy, market, wallet */
    public static function cellParts(string $scope): array
    {
        return array_pad(explode('|', substr($scope, strlen(self::CELL_PREFIX))), 3, '');
    }

    public static function strategyScope(string $id): string
    {
        return self::STRATEGY_PREFIX.$id;
    }

    public static function modeKey(string $strategy, string $market, string $wallet): string
    {
        return $strategy.'|'.$market.'|'.$wallet;
    }

    /** The definition of a key in a scope, or null when the scope does not have it. */
    public static function definition(string $scope, string $key): ?array
    {
        if ($scope === self::SCOPE_ACCOUNT) {
            return self::account()[$key] ?? null;
        }
        if ($scope === self::SCOPE_MODE) {
            return ['label' => 'Mode', 'type' => 'choice', 'default' => self::DEFAULT_MODE, 'options' => self::MODES,
                'order' => array_keys(self::MODES)];
        }
        if ($scope === self::SCOPE_DEFAULT || str_starts_with($scope, self::STRATEGY_PREFIX) || str_starts_with($scope, self::CELL_PREFIX)) {
            $d = self::rules()[$key] ?? (str_starts_with($scope, self::CELL_PREFIX) ? self::sizeRules()[$key] ?? null : null);

            return $d === null ? null : ($d['type'] === 'level' ? $d + ['options' => self::LEVELS, 'order' => ['hard', 'soft', 'off']] : $d);
        }

        return null;
    }

    /** safer | riskier | neutral | same */
    public static function direction(array $def, mixed $old, mixed $new): string
    {
        if (self::same($def, $old, $new)) {
            return 'same';
        }
        if ($def['type'] === 'number') {
            if (! isset($def['riskier'])) {
                return 'neutral';
            }
            $up = bccomp((string) $new, (string) $old, 6) > 0;

            return ($def['riskier'] === 'up') === $up ? 'riskier' : 'safer';
        }
        if ($def['type'] === 'set') {
            return array_diff((array) $new, (array) $old) !== [] ? 'riskier' : 'safer';
        }
        if (isset($def['rank'])) {
            $a = $def['rank'][$old] ?? 0;
            $b = $def['rank'][$new] ?? max($def['rank']);

            return $b === $a ? 'neutral' : ($b > $a ? 'riskier' : 'safer');
        }
        if (isset($def['order'])) {
            return array_search($new, $def['order'], true) > array_search($old, $def['order'], true) ? 'riskier' : 'safer';
        }
        if (in_array($new, $def['riskier_to'] ?? [], true)) {
            return 'riskier';
        }

        return 'neutral';
    }

    public static function same(array $def, mixed $a, mixed $b): bool
    {
        if ($def['type'] === 'number') {
            return is_numeric($a) && is_numeric($b) && bccomp((string) $a, (string) $b, 6) === 0;
        }
        if ($def['type'] === 'set') {
            $a = (array) $a;
            $b = (array) $b;
            sort($a);
            sort($b);

            return $a === $b;
        }

        return $a === $b;
    }

    /** The value in its stored form; InvalidArgumentException with a plain reason when it is not allowed. */
    public static function clean(array $def, mixed $value): string|array
    {
        $fail = static fn (string $why) => throw new InvalidArgumentException($why);
        if ($def['type'] === 'number') {
            $v = str_replace(['−', '–', ',', ' '], ['-', '-', '', ''], trim((string) $value));
            if (! is_numeric($v)) {
                $fail('must be a number');
            }
            if (! empty($def['integer']) && ! ctype_digit(ltrim($v, '-'))) {
                $fail('must be a whole number');
            }
            if (isset($def['min']) && bccomp($v, $def['min'], 6) < 0) {
                $fail('must be at least '.$def['min']);
            }
            if (isset($def['ceiling']) && bccomp($v, $def['ceiling'], 6) > 0) {
                $fail('the safety ceiling is '.$def['ceiling']);
            }
            $v = str_contains($v, '.') ? rtrim(rtrim($v, '0'), '.') : $v;

            return $v === '-0' ? '0' : $v;
        }
        if ($def['type'] === 'set') {
            $v = array_values(array_unique(array_filter((array) $value, 'is_string')));
            if (array_diff($v, array_keys($def['options'])) !== []) {
                $fail('unknown choice');
            }
            sort($v);

            return $v;
        }
        $options = $def['options'] ?? [];

        if (! is_string($value) || ! array_key_exists($value, $options)) {
            $fail('unknown choice');
        }

        return $value;
    }
}
