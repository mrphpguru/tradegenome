<?php

namespace App\Domain\Strategy\Support;

use App\Domain\StrategyCompiler\Blocks\PerpRules;
use Carbon\CarbonImmutable;

/**
 * A chart rule's backtest told in money (owner 23 Dec 2026, crypto Check step, mockup 122 v2): the trades' net R (after
 * fees and slippage, as Sentinel wrote them) sized by the rule's own money settings (ir.money, config/perp_rules.json):
 * a fixed amount at risk per trade, or a % of a wallet that grows and shrinks. Read only, derived on every read, nothing
 * stored. Return is never given without its period and worst fall.
 */
final class BacktestNumbers
{
    /**
     * The day a test period starts or ends, as people read it: test days are IST calendar days (bench: from = IST
     * midnight of the first data day, to = the cut, exclusive), so both are shown in IST and the end as its last day.
     * The one formatter for every page that prints a test's dates (owner check 24 Dec 2026: gold showed 8 Jan for 9 Jan).
     */
    public static function testDay(mixed $ms, bool $end = false, string $format = 'j M Y'): ?string
    {
        return is_numeric($ms) ? \Carbon\CarbonImmutable::createFromTimestampMs((int) $ms - ($end ? 1 : 0))->timezone('Asia/Kolkata')->format($format) : null;
    }

    /**
     * @param  list<array<string, mixed>>  $trades  TestRunTrades::rows (r, ms, dir, entry, stop, exit, net_pts, ses)
     * @param  array<string, mixed>  $result  the run's result (from_ms, to_ms, random_beaten_pct, sealed, second_market)
     * @param  array<string, mixed>  $money  ir.money
     */
    public static function of(array $trades, array $result, array $money, ?string $market, string $tz): ?array
    {
        $rows = array_values(array_filter($trades, fn ($t) => isset($t['r'], $t['ms'])));
        if ($rows === [] || PerpRules::errors($money) !== []) {
            return null;
        }
        $wallet = PerpRules::wallet($money['wallet']);
        $pct = $money['size']['mode'] === 'pct';
        $start = (float) $money['test_wallet'];
        $eq = $peak = $start;
        $fall = $fallPct = 0.0;
        $won = $lost = $costs = $risked = 0.0;
        $wins = $losses = $run = $longest = 0;
        $curve = [$start];
        $days = $sessions = [];
        $liq = 0;
        $margins = [];
        $reach = PerpRules::liquidationDistance((float) $money['leverage']);
        foreach ($rows as $t) {
            $risk = $pct ? $eq * (float) $money['size']['value'] / 100 : (float) $money['size']['value'];
            $pnl = (float) $t['r'] * $risk;
            $eq += $pnl;
            $curve[] = $eq;
            $peak = max($peak, $eq);
            if ($peak - $eq > $fall) {
                $fall = $peak - $eq;
                $fallPct = $peak > 0 ? 100 * $fall / $peak : 0.0;
            }
            if ($pnl > 0) {
                $won += $pnl;
                $wins++;
                $run = 0;
            } elseif ($pnl < 0) {
                $lost += -$pnl;
                $losses++;
                $longest = max($longest, ++$run);
            }
            $day = CarbonImmutable::createFromTimestampMs((int) $t['ms'])->timezone($tz)->toDateString();
            $days[$day] = ($days[$day] ?? 0) + $pnl;
            $ses = (string) ($t['ses'] ?? '');
            if ($ses !== '') {
                $sessions[$ses] = ($sessions[$ses] ?? 0) + $pnl;
            }
            $entry = is_numeric($t['entry'] ?? null) ? (float) $t['entry'] : 0.0;
            $stop = is_numeric($t['stop'] ?? null) ? (float) $t['stop'] : 0.0;
            $span = abs($entry - $stop);
            if ($entry > 0 && $span / $entry >= $reach) {
                $liq++;
            }
            if ($entry > 0 && $span > 0) {
                $margins[] = PerpRules::marginOf($risk / $span * $entry, (float) $money['leverage']);
            }
            if ($span > 0 && is_numeric($t['exit'] ?? null) && is_numeric($t['net_pts'] ?? null)) {
                $gross = ((float) $t['exit'] - $entry) * (($t['dir'] ?? 'long') === 'short' ? -1 : 1);
                $risked += $risk;
                $costs += max(0.0, ($gross - (float) $t['net_pts']) / $span * $risk);
            }
        }
        $from = (int) ($result['from_ms'] ?? $rows[0]['ms']);
        $to = (int) ($result['to_ms'] ?? end($rows)['ms']);
        $years = max(1 / 365, ($to - $from) / 86_400_000 / 365);
        $returnPct = 100 * ($eq - $start) / $start;
        $yearly = $eq > 0 ? 100 * ((($eq / $start) ** (1 / $years)) - 1) : -100.0;
        $per = $pct ? $start * (float) $money['size']['value'] / 100 : (float) $money['size']['value'];
        $toMoney = fn ($r) => $r === null ? null : (float) $r * $per;
        $n = count($rows);

        return [
            'symbol' => $wallet['symbol'], 'wallet' => $wallet['name'], 'compounds' => $pct,
            'from_ms' => $from, 'to_ms' => $to, 'months' => round(($to - $from) / 86_400_000 / 30.44, 1),
            'start' => $start, 'final' => $eq, 'net' => $eq - $start, 'return_pct' => $returnPct, 'yearly_pct' => $yearly,
            'trades' => $n, 'per_week' => round($n / max(1, ($to - $from) / 604_800_000), 1),
            'wins' => $wins, 'losses' => $losses, 'win_pct' => round(100 * $wins / $n),
            'avg_win' => $wins ? $won / $wins : null, 'avg_loss' => $losses ? -$lost / $losses : null,
            'avg_win_r' => $wins ? array_sum(array_filter(array_column($rows, 'r'), fn ($r) => $r > 0)) / $wins : null,
            'avg_loss_r' => $losses ? array_sum(array_filter(array_column($rows, 'r'), fn ($r) => $r < 0)) / $losses : null,
            'per_trade' => ($eq - $start) / $n, 'per_trade_r' => array_sum(array_column($rows, 'r')) / $n,
            'profit_factor' => $lost > 0 ? $won / $lost : null,
            'costs' => $costs, 'cost_pct' => $risked > 0 ? 100 * $costs / $risked : null, 'cost_warn_pct' => PerpRules::costWarnPct(), 'fall' => -$fall, 'fall_pct' => -$fallPct,
            'return_to_fall' => $fallPct > 0 ? $yearly / $fallPct : null,
            'losing_run' => $longest, 'worst_day' => $days === [] ? 0.0 : min(0.0, min($days)),
            'margin_avg' => $margins === [] ? null : array_sum($margins) / count($margins), 'margin_max' => $margins === [] ? null : max($margins),
            'liquidated' => $liq, 'leverage' => $money['leverage'], 'liquidation_pct' => 100 * $reach,
            'sessions' => $sessions, 'curve' => $curve,
            'random_beaten_pct' => $result['random_beaten_pct'] ?? null,
            'sealed' => isset($result['sealed']['trades']) ? ['trades' => (int) $result['sealed']['trades'], 'money' => $toMoney($result['sealed']['net_r'] ?? null)] : null,
            'second' => isset($result['second_market']['market']) ? ['market' => $result['second_market']['market'], 'trades' => (int) $result['second_market']['trades'],
                'money' => $toMoney($result['second_market']['net_r'] ?? null)] : null,
        ];
    }

    /** An SVG polyline's points for the money line (0..w × 0..h, top = most). */
    public static function points(array $curve, int $w = 600, int $h = 120): string
    {
        $n = count($curve);
        if ($n < 2) {
            return '';
        }
        [$lo, $hi] = [min($curve), max($curve)];
        $span = $hi - $lo ?: 1;
        $out = [];
        foreach ($curve as $i => $v) {
            $out[] = round($i * $w / ($n - 1), 1).','.round(6 + ($hi - $v) / $span * ($h - 12), 1);
        }

        return implode(' ', $out);
    }
}
