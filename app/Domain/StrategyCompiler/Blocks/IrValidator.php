<?php

namespace App\Domain\StrategyCompiler\Blocks;

use DateTimeZone;

/**
 * Checks a strategy IR v1 (contracts/strategy_ir.schema.json) against the rule blocks. Returns plain-words errors,
 * each prefixed with where it is; an empty list means the IR can be stored as a version and tested.
 */
final class IrValidator
{
    private const TOP = ['ir_version', 'vocabulary_version', 'key', 'name', 'source', 'market', 'tf', 'tz', 'days',
        'max_trades_per_day', 'day_limits', 'side', 'direction_from', 'setup', 'ways', 'entry', 'stop', 'target', 'manage', 'exit', 'position', 'money'];

    private const REQUIRED = ['ir_version', 'vocabulary_version', 'key', 'name', 'market', 'tf', 'tz', 'days', 'setup',
        'entry', 'stop', 'target', 'exit'];

    private const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    /** @var list<string> */
    private array $errors = [];

    /** @var array<string, array> step id => its block definition */
    private array $steps = [];

    /** @var list<array<string,mixed>> the rule's setup, for a target measured from its start */
    private array $starts = [];

    /** The rule's market: which session set its named windows come from. */
    private ?string $market = null;

    public function __construct(private readonly Vocabulary $vocabulary)
    {
    }

    /** @return list<string> */
    public function validate(array $ir): array
    {
        $this->errors = [];
        $this->steps = [];
        $this->market = is_string($ir['market'] ?? null) ? $ir['market'] : null;

        foreach (array_diff(array_keys($ir), self::TOP) as $k) {
            $this->err($k, 'is not part of the rule format');
        }
        foreach (self::REQUIRED as $k) {
            if (! array_key_exists($k, $ir)) {
                $this->err($k, 'is missing');
            }
        }
        if ($this->errors !== []) {
            return $this->errors;
        }

        $this->top($ir);
        $this->starts = is_array($ir['setup']) ? $ir['setup'] : [];
        $this->setup($ir['setup']);
        $this->marketHours($ir);
        $this->roleBlock('entry', $ir['entry'], 'entry');
        $mins = ['1m' => 1, '3m' => 3, '5m' => 5, '15m' => 15, '30m' => 30, '1h' => 60, '4h' => 240, '1d' => 1440];
        $wait = $ir['entry']['params']['wait_tf'] ?? 'none';  // mtf-entry-1 (29 Dec 2026): the entry's own timeframe is smaller than the signal's
        if ($wait !== 'none' && isset($mins[$wait]) && ($mins[$wait] >= ($mins[$ir['tf'] ?? ''] ?? PHP_INT_MAX))) {
            $this->err('entry.params.wait_tf', 'must be a smaller timeframe than the rule\'s '.strtoupper((string) ($ir['tf'] ?? '')).' signal');
        }
        $this->roleBlock('stop', $ir['stop'], 'stop');
        $this->roleBlock('target', $ir['target'], 'target');
        foreach (['manage' => 4, 'exit' => 3] as $part => $max) {
            $list = $ir[$part] ?? [];
            if (! is_array($list) || ! array_is_list($list) || count($list) > $max) {
                $this->err($part, "must be a list of at most {$max} blocks");

                continue;
            }
            foreach ($list as $i => $b) {
                $this->roleBlock("{$part}[{$i}]", $b, $part);
            }
        }
        $this->ways($ir['ways'] ?? []);
        $this->exits($ir);
        $this->direction($ir);
        $this->position($ir);
        if (array_key_exists('money', $ir)) {
            foreach (PerpRules::errors($ir['money']) as $e) {
                $this->err('money', $e);
            }
        }

        return $this->errors;
    }

    private function top(array $ir): void
    {
        if (! in_array($ir['ir_version'], [1, 2], true)) {
            $this->err('ir_version', 'must be 1 or 2');
        }
        if ($ir['vocabulary_version'] !== $this->vocabulary->version()) {
            $this->err('vocabulary_version', 'must be '.$this->vocabulary->version());
        }
        if (! is_string($ir['key']) || ! preg_match('/^[a-z0-9][a-z0-9-]{1,48}$/', $ir['key'])) {
            $this->err('key', 'must be lower-case letters, digits and dashes (2–49)');
        }
        if (! is_string($ir['name']) || mb_strlen($ir['name']) < 3 || mb_strlen($ir['name']) > 80) {
            $this->err('name', 'must be 3–80 characters');
        }
        if (isset($ir['source']) && (! is_array($ir['source']) || array_diff(array_keys($ir['source']), ['url', 'creator', 'title', 'instrument', 'steps']) !== [])) {
            $this->err('source', 'may only hold url, creator, title, instrument and steps');
        }
        if (! in_array($ir['market'], $this->vocabulary->markets(), true)) {
            $this->err('market', 'is not one of '.implode(', ', $this->vocabulary->markets()));
        }
        if (! in_array($ir['tf'], $this->vocabulary->timeframes(), true)) {
            $this->err('tf', 'is not a known timeframe');
        }
        if (! is_string($ir['tz']) || ! in_array($ir['tz'], DateTimeZone::listIdentifiers(), true)) {
            $this->err('tz', 'must be an IANA time zone such as Europe/London');
        }
        $days = $ir['days'];
        if (! is_array($days) || $days === [] || ! array_is_list($days) || array_diff($days, self::DAYS) !== [] || count(array_unique($days)) !== count($days)) {
            $this->err('days', 'must be a non-empty list of mon…sun without repeats');
        }
        $max = $ir['max_trades_per_day'] ?? 1;
        if (! is_int($max) || $max < 1 || $max > 20) {
            $this->err('max_trades_per_day', 'must be a whole number 1–20');
        }
        if (array_key_exists('day_limits', $ir)) {
            $this->dayLimits($ir['day_limits']);
        }
        if (! in_array($ir['side'] ?? 'both', ['long', 'short', 'both'], true)) {
            $this->err('side', 'must be long, short or both');
        }
    }

    /**
     * What the rule trades (rule format v2, SC-1 R19, owner 20 Dec 2026): legs from the option libraries, checked by
     * OptionCatalog (the same answers as Sentinel's options/catalog.py). No position = the chart itself.
     */
    private function position(array $ir): void
    {
        $pos = $ir['position'] ?? null;
        if ($pos !== null && ! is_array($pos)) {
            $this->err('position', 'must be an object');

            return;
        }
        $options = ! OptionCatalog::tradesChart($pos);
        if ($options && $ir['ir_version'] !== 2) {
            $this->err('ir_version', 'must be 2 for a rule that trades option legs');
        }
        foreach (OptionCatalog::errors($pos, is_string($ir['market'] ?? null) ? $ir['market'] : null) as $e) {
            $this->err('position', $e);
        }
        if (! $options && (($ir['stop']['params']['at'] ?? null) === 'none')) {
            $this->err('stop.params.at', "'none' needs an option position: a chart trade needs a stop");
        }
    }

    /**
     * Which way? (owner 21 Dec 2026): Buy-if / Sell-if boxes. Every line of a box must hold when the start fires; boxes on
     * one side are OR; one side wins = the direction.
     */
    private function ways(mixed $ways): void
    {
        if (! is_array($ways) || ! array_is_list($ways) || count($ways) > 6) {
            $this->err('ways', 'must be a list of at most 6 boxes');

            return;
        }
        foreach ($ways as $w => $way) {
            $at = "ways[{$w}]";
            if (! is_array($way) || array_diff(array_keys($way), ['side', 'all']) !== [] || ! in_array($way['side'] ?? null, ['long', 'short', 'any'], true)) {
                $this->err($at, 'must be {side: long, short or any, all: [lines]}');

                continue;
            }
            $lines = $way['all'] ?? null;
            if (! is_array($lines) || ! array_is_list($lines) || $lines === [] || count($lines) > 6) {
                $this->err("{$at}.all", 'needs 1–6 lines: add a line or remove the box');

                continue;
            }
            foreach ($lines as $i => $b) {
                $this->roleBlock("{$at}.all[{$i}]", $b, 'only_if');
                $p = is_array($b) ? (array) ($b['params'] ?? []) : [];
                if (in_array($b['block'] ?? null, ['ema_pair', 'price_between_emas'], true) && is_int($p['fast'] ?? null) && is_int($p['slow'] ?? null) && $p['fast'] >= $p['slow']) {
                    $this->err("{$at}.all[{$i}].params.fast", 'must be shorter than the slow EMA');
                }
                if (($b['block'] ?? null) === 'macd_level' && is_int($p['fast'] ?? null) && is_int($p['slow'] ?? null) && $p['fast'] >= $p['slow']) {
                    $this->err("{$at}.all[{$i}].params.fast", 'must be shorter than the slow one');
                }
                if (($b['block'] ?? null) === 'expiry_day' && OptionCatalog::underlyingOfMarket($this->market) === null) {
                    $this->err("{$at}.all[{$i}].block", 'this market has no options, so it has no expiry day');
                }
            }
        }
    }

    private function dayLimits(mixed $d): void
    {
        $count = fn ($v) => is_int($v) && $v >= 1 && $v <= 20;
        if (! is_array($d) || $d === [] || array_is_list($d) || array_diff(array_keys($d), ['max_losses', 'max_wins', 'max_loss_r', 'max_consecutive_losses', 'after_losses', 'wait_after_stop_min', 'skip_expiry', 'same_side']) !== []) {
            $this->err('day_limits', 'may hold max_losses, max_wins, max_loss_r, max_consecutive_losses, after_losses, wait_after_stop_min, skip_expiry and same_side (at least one)');

            return;
        }
        foreach (['max_losses', 'max_wins', 'max_consecutive_losses'] as $k) {
            if (array_key_exists($k, $d) && ! $count($d[$k])) {
                $this->err("day_limits.{$k}", 'must be a whole number 1–20');
            }
        }
        if (array_key_exists('same_side', $d) && $d['same_side'] !== true) {
            $this->err('day_limits.same_side', 'is true or left out');
        }
        if (array_key_exists('max_loss_r', $d) && ! ((is_int($d['max_loss_r']) || is_float($d['max_loss_r'])) && $d['max_loss_r'] >= 0.5 && $d['max_loss_r'] <= 20)) {
            $this->err('day_limits.max_loss_r', 'must be a number of R from 0.5 to 20');
        }
        if (array_key_exists('wait_after_stop_min', $d) && ! (is_int($d['wait_after_stop_min']) && $d['wait_after_stop_min'] >= 1 && $d['wait_after_stop_min'] <= 600)) {
            $this->err('day_limits.wait_after_stop_min', 'must be a whole number of minutes 1–600');
        }
        if (array_key_exists('skip_expiry', $d)) {
            if (! in_array($d['skip_expiry'], ['week', 'month'], true)) {
                $this->err('day_limits.skip_expiry', 'must be week or month');
            } elseif (OptionCatalog::underlyingOfMarket($this->market) === null) {
                $this->err('day_limits.skip_expiry', 'this market has no options, so it has no expiry day');
            }
        }
        if (array_key_exists('after_losses', $d)) {
            $a = $d['after_losses'];
            if (! is_array($a) || array_diff(array_keys($a), ['count', 'tf']) !== [] || ! $count($a['count'] ?? null)) {
                $this->err('day_limits.after_losses.count', 'must be a whole number 1–20');
            }
            if (! in_array($a['tf'] ?? null, $this->vocabulary->timeframes(), true)) {
                $this->err('day_limits.after_losses.tf', 'must be a known timeframe');
            }
        }
    }

    private function setup(mixed $setup): void
    {
        if (! is_array($setup) || ! array_is_list($setup) || $setup === [] || count($setup) > 8) {
            $this->err('setup', 'must be a list of 1–8 steps');

            return;
        }
        foreach ($setup as $i => $step) {
            $at = "setup[{$i}]";
            if (! is_array($step)) {
                $this->err($at, 'must be a step');

                continue;
            }
            foreach (array_diff(array_keys($step), ['id', 'block', 'params', 'window', 'within_bars']) as $k) {
                $this->err("{$at}.{$k}", 'is not part of a step');
            }
            $id = $step['id'] ?? null;
            if (! is_string($id) || ! preg_match('/^[a-z][a-z0-9_]{0,15}$/', $id)) {
                $this->err("{$at}.id", 'must be a short lower-case name');

                continue;
            }
            if (isset($this->steps[$id])) {
                $this->err("{$at}.id", "'{$id}' is used twice");

                continue;
            }
            $def = $this->blockOf($at, $step, 'setup');
            if ($def === null) {
                continue;
            }
            $sp = (array) ($step['params'] ?? []);
            if (($step['block'] ?? null) === 'ema_cross' && is_int($sp['fast'] ?? null) && is_int($sp['slow'] ?? null) && $sp['fast'] >= $sp['slow'] && $sp['fast'] <= $def['params']['fast']['max']) {
                $this->err("{$at}.params.fast", 'must be shorter than the slow EMA');
            }
            if (($step['block'] ?? null) === 'macd_cross' && is_int($sp['fast'] ?? null) && is_int($sp['slow'] ?? null) && $sp['fast'] >= $sp['slow'] && $sp['fast'] <= $def['params']['fast']['max']) {
                $this->err("{$at}.params.fast", 'must be shorter than the slow one');
            }
            $this->timing($at, $step, $def, $i);
            $this->params($at, $def, $step['params'] ?? [], (string) ($step['block'] ?? ''));
            $this->steps[$id] = $def;
        }
    }

    /** A clock start or exit while an Indian market is shut would never trade (owner's test 25 Dec 2026). */
    private function marketHours(array $ir): void
    {
        $hours = \App\Domain\MarketData\Sessions\SessionCatalog::clockHours($this->market);
        if ($hours === null || ($ir['tz'] ?? null) !== $hours['tz']) {
            return;
        }
        foreach (is_array($ir['setup']) ? $ir['setup'] : [] as $i => $s) {
            $t = $s['window']['from'] ?? null;
            if (($s['block'] ?? null) === 'at_time' && $this->isTime($t) && ($t < $hours['open'] || $t >= $hours['close'])) {
                $this->err("setup[{$i}].window", "the market is closed at {$t}");
            }
        }
        foreach (is_array($ir['exit']) ? $ir['exit'] : [] as $i => $b) {
            $t = $b['params']['at'] ?? null;
            if (($b['block'] ?? null) === 'time_exit' && $this->isTime($t) && ($t <= $hours['open'] || $t > $hours['close'])) {
                $this->err("exit[{$i}].params.at", "the market is closed at {$t}");
            }
        }
    }

    private function timing(string $at, array $step, array $def, int $i): void
    {
        $window = $step['window'] ?? null;
        $within = $step['within_bars'] ?? null;
        if ($window !== null && $within !== null) {
            $this->err($at, 'has both a window and within_bars; give one');
        }
        if (($step['block'] ?? '') === 'marks' && ($window !== null || $within !== null)) {
            $this->err($at, 'marks its sessions at their own times; it takes no window');
        }
        if (is_array($window) && array_key_exists('session', $window)) {
            $named = \App\Domain\MarketData\Sessions\SessionCatalog::namedWindow((string) $window['session']);
            $sets = \App\Domain\MarketData\Sessions\SessionCatalog::setOf($this->market);
            if (array_diff(array_keys($window), ['session', 'minutes', 'part']) !== [] || $named === null) {
                $this->err("{$at}.window", 'must name a session from the session catalog');
            } elseif (! in_array($sets, $named['sets'], true)) {
                $this->err("{$at}.window", "'{$window['session']}' is not a session of this market");
            } elseif (array_key_exists('part', $window) && ($window['part'] !== 'after' || $i > 0 || isset($window['minutes']) || isset($named['minutes'])
                || ! in_array('over', \App\Domain\MarketData\Sessions\SessionCatalog::sessionWhens(\App\Domain\MarketData\Sessions\SessionCatalog::sessionStart(
                    ['block' => 'at_time', 'window' => ['session' => $window['session']]])['session']), true))) {
                $this->err("{$at}.window.part", "can only be 'after', on the first step, for a session that ends before the market closes");
            } elseif (array_key_exists('minutes', $window) && (! is_int($window['minutes']) || $window['minutes'] < 5 || $window['minutes'] > 1440)) {
                // an initial balance's own length, or the first N minutes of any session (owner 28 Dec 2026: "first 3 hours of London")
                $this->err("{$at}.window.minutes", 'must be 5–1440 minutes');
            }
        } elseif ($window !== null) {
            $from = $window['from'] ?? null;
            $to = $window['to'] ?? null;
            if (! is_array($window) || array_diff(array_keys($window), ['from', 'to']) !== [] || ! $this->isTime($from) || ! $this->isTime($to)) {
                $this->err("{$at}.window", 'must be {from, to} as HH:MM');
            } elseif ($from > $to || ($from === $to && ($step['block'] ?? null) !== 'at_time')) {
                $this->err("{$at}.window", 'must end after it starts on the same day');
            }
        }
        if ($within !== null && (! is_int($within) || $within < 1 || $within > 500 || $i === 0)) {
            $this->err("{$at}.within_bars", $i === 0 ? 'the first step needs a window' : 'must be 1–500 candles');
        }
        if (! ($def['needs_window'] ?? false) && $def['kind'] === 'event' && $i === 0 && $window === null && $within === null) {
            $this->err($at, 'the first step needs a window (from, to)');
        }
        if (($def['needs_window'] ?? false) && $window === null && ($def['kind'] === 'window' || $within === null)) {
            $this->err($at, ($def['kind'] === 'window' ? 'needs a window (from, to)' : 'needs a window or within_bars'));
        }
    }

    private function roleBlock(string $at, mixed $b, string $role): void
    {
        if (! is_array($b)) {
            $this->err($at, 'must be a block');

            return;
        }
        foreach (array_diff(array_keys($b), ['block', 'params']) as $k) {
            $this->err("{$at}.{$k}", 'is not part of a block');
        }
        $def = $this->blockOf($at, $b, $role);
        if ($def !== null) {
            $this->params($at, $def, $b['params'] ?? [], $b['block']);
        }
    }

    private function blockOf(string $at, array $b, string $role): ?array
    {
        $name = $b['block'] ?? null;
        $def = is_string($name) ? $this->vocabulary->block($name) : null;
        if ($def === null) {
            $this->err("{$at}.block", "'".(is_string($name) ? $name : '?')."' is not a known block");

            return null;
        }
        if ($def['role'] !== $role) {
            $this->err("{$at}.block", "'{$name}' is a {$def['role']} block, not {$role}");

            return null;
        }

        return $def;
    }

    private function params(string $at, array $def, mixed $params, ?string $name = null): void
    {
        if (! is_array($params) || ($params !== [] && array_is_list($params))) {
            $this->err("{$at}.params", 'must be named settings');

            return;
        }
        $spec = $def['params'];
        foreach (array_diff(array_keys($params), array_keys($spec)) as $k) {
            $this->err("{$at}.params.{$k}", 'is not a setting of '.$def['label']);
        }
        foreach ($spec as $p => $s) {
            if (! array_key_exists($p, $params)) {
                if ($s['required'] ?? false) {
                    $this->err("{$at}.params.{$p}", 'is required');
                }

                continue;
            }
            $this->value("{$at}.params.{$p}", $s, $params[$p]);
        }
        $this->conditional($at, $name, $params);
    }

    private function value(string $at, array $s, mixed $v): void
    {
        $tfs = $this->vocabulary->timeframes();
        $ok = match ($s['type']) {
            'timeframe' => in_array($v, $tfs, true),
            'timeframes' => is_array($v) && array_is_list($v) && count($v) >= ($s['min_items'] ?? 1) && count($v) <= ($s['max_items'] ?? 3)
                && array_diff($v, $tfs) === [] && count(array_unique($v)) === count($v),
            'int' => is_int($v) && $this->inRange($v, $s),
            'number' => (is_int($v) || is_float($v)) && $this->inRange($v, $s),
            'bool' => is_bool($v),
            'enum' => in_array($v, $s['values'], true),
            'enums' => is_array($v) && array_is_list($v) && count($v) >= ($s['min_items'] ?? 1) && array_diff($v, $s['values']) === []
                && count(array_unique($v)) === count($v),
            'time' => $this->isTime($v),
            'marks' => is_array($v) && array_is_list($v) && count($v) >= ($s['min_items'] ?? 1) && count($v) <= ($s['max_items'] ?? 6)
                && count(array_unique($v)) === count($v) && array_filter($v, fn ($x) => ! MarkCatalog::valid($x, $this->market)) === [],
            'ref' => $this->ref($v, $s['needs'] ?? []),
            'level' => $v === 'signal_candle' || $this->ref($v, []),
            default => false,
        };
        if (! $ok) {
            $this->err($at, match ($s['type']) {
                'timeframe' => 'must be a known timeframe',
                'timeframes' => 'must be a list of different known timeframes',
                'int', 'number' => 'must be a '.($s['type'] === 'int' ? 'whole ' : '').'number'.(isset($s['min']) ? " {$s['min']}–{$s['max']}" : ''),
                'bool' => 'must be true or false',
                'enum' => 'must be one of '.implode(', ', $s['values']),
                'enums' => 'must be a list of different choices from '.implode(', ', $s['values']),
                'time' => 'must be HH:MM',
                'marks' => 'must tick 1–'.($s['max_items'] ?? 6).' different sessions or levels of this market',
                default => 'must name an earlier step'.(($s['needs'] ?? []) !== [] ? ' with '.implode(' and ', $s['needs']) : '').", e.g. 'step' or 'step.output'",
            });
        }
    }

    private function conditional(string $at, ?string $name, array $p): void
    {
        $need = $name === null ? null : self::needed($name, $p);
        if ($need !== null && ! array_key_exists($need, $p)) {
            $this->err("{$at}.params.{$need}", 'is required for this choice');
        }
        if ($name === 'order' && ($p['at'] ?? 'signal_candle') === 'signal_candle' && ($p['type'] ?? '') !== 'close' && ! $this->hasStepOutput('candle')) {
            $this->err("{$at}.params.at", 'needs a setup step that makes a candle (break, sweep, candle, …)');
        }
        if ($name === 'stop' && ($p['at'] ?? '') === 'signal_candle' && ! $this->hasStepOutput('candle')) {
            $this->err("{$at}.params.at", 'needs a setup step that makes a candle');
        }
        if ($name === 'stop' && ($p['at'] ?? '') === 'line' && ! $this->hasStepOutput('line')) {
            $this->err("{$at}.params.at", 'needs a trend line, level, market structure or zone step');
        }
        if ($name === 'target' && str_starts_with((string) ($p['kind'] ?? ''), 'move_') && ! self::hasMove($this->starts)) {
            $this->err("{$at}.params.kind", 'needs a start on a Fibonacci pullback that price touches or goes past, then turns away from');
        }
    }

    /** Whether a start gives the last move a target can measure from: a Fibonacci pullback, traded the move's way. */
    public static function hasMove(array $setup): bool
    {
        return collect($setup)->contains(fn ($st) => ($st['block'] ?? null) === 'zone' && ($st['params']['zone'] ?? null) === 'fib'
            && in_array($st['params']['what'] ?? 'bounce', ['bounce', 'sweep'], true));
    }

    /**
     * Settings that only apply to one choice of another setting: block => [the choosing setting, [choice => setting]].
     */
    public const CONDITIONAL = [
        'stop' => ['at', ['level' => 'level', 'points' => 'points', 'atr' => 'atr_mult']],
        'candle_shape' => ['where', ['level' => 'items']],
        'target' => ['kind', ['r' => 'r', 'level' => 'level', 'points' => 'points']],
        'manage' => ['kind', ['breakeven' => 'at_r', 'half_off' => 'at_r', 'trail_atr' => 'atr_mult', 'trail_swing' => 'tf']],
    ];

    /** The setting the current choice of a block needs, if any. */
    public static function needed(string $block, array $params): ?string
    {
        [$by, $map] = self::CONDITIONAL[$block] ?? [null, []];

        return $by === null ? null : ($map[$params[$by] ?? ''] ?? null);
    }

    /** When to exit (owner 21 Dec 2026): each exit once; a signal flip needs a Which-way box to flip to. */
    private function exits(array $ir): void
    {
        $names = array_map(fn ($b) => $b['block'] ?? null, is_array($ir['exit'] ?? null) ? $ir['exit'] : []);
        if (count($names) !== count(array_unique($names))) {
            $this->err('exit', 'each exit at most once');
        }
        if (in_array('signal_flip', $names, true)) {
            $sides = array_unique(array_map(fn ($w) => $w['side'] ?? null, is_array($ir['ways'] ?? null) ? $ir['ways'] : []));
            if (! in_array('long', $sides, true) || ! in_array('short', $sides, true)) {
                $this->err('exit', 'the signal flip needs a Buy if box and a Sell if box (Which way?)');
            }
        }
    }

    private function direction(array $ir): void
    {
        $from = $ir['direction_from'] ?? null;
        if ($from !== null && ! in_array('direction', $this->steps[$from]['outputs'] ?? [], true)) {
            $this->err('direction_from', 'must name a setup step that gives a direction');
        }
        $sided = array_filter($ir['ways'] ?? [], fn ($w) => in_array($w['side'] ?? null, ['long', 'short'], true)) !== [];
        if (($ir['side'] ?? 'both') === 'both' && $from === null && ! $sided && ! OptionCatalog::fixedLegs($ir['position'] ?? null)) {
            $this->err('direction_from', "is required when side is 'both'");
        }
    }

    private function ref(mixed $v, array $needs): bool
    {
        if (! is_string($v)) {
            return false;
        }
        if (str_starts_with($v, 'lvl:')) {  // a global level (config/levels.json, SB-4 P1)
            return LevelRegistry::valid($v, $this->market, $needs);
        }
        [$id, $out] = array_pad(explode('.', $v, 2), 2, null);
        $def = $this->steps[$id] ?? null;
        if ($def === null) {
            return false;
        }
        if ($out !== null) {
            return in_array($out, $def['outputs'], true);
        }

        return $needs === [] ? false : array_diff($needs, $def['outputs']) === [];
    }

    private function hasStepOutput(string $out): bool
    {
        foreach ($this->steps as $def) {
            if (in_array($out, $def['outputs'], true)) {
                return true;
            }
        }

        return false;
    }

    private function inRange(int|float $v, array $s): bool
    {
        return (! isset($s['min']) || $v >= $s['min']) && (! isset($s['max']) || $v <= $s['max']);
    }

    private function isTime(mixed $v): bool
    {
        return is_string($v) && (bool) preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $v);
    }

    private function err(string $at, string $msg): void
    {
        $this->errors[] = "{$at}: {$msg}";
    }
}
