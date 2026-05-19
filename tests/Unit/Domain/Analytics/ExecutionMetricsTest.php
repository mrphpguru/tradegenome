<?php

namespace Tests\Unit\Domain\Analytics;

use App\Domain\Analytics\Metrics\AverageHoldDuration;
use App\Domain\Analytics\Metrics\AverageR;
use App\Domain\Analytics\Metrics\Expectancy;
use App\Domain\Analytics\Metrics\MaxDrawdown;
use App\Domain\Analytics\Metrics\MedianR;
use App\Domain\Analytics\Metrics\TradeCount;
use App\Domain\Analytics\Metrics\WinRate;
use App\Domain\Execution\Models\StrategyExecution;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Tests\TestCase;

/**
 * Pure-function tests for the execution-based metric calculators.
 * No DB — executions are instantiated in-memory.
 */
class ExecutionMetricsTest extends TestCase
{
    // ───────────────────────── TradeCount ─────────────────────────

    public function test_trade_count_on_empty_collection(): void
    {
        $value = (new TradeCount)->calculate(collect());
        $this->assertSame('0', $value->value);
        $this->assertSame(0, $value->sampleSize);
        $this->assertSame('count', $value->unit);
    }

    public function test_trade_count_returns_collection_size(): void
    {
        $value = (new TradeCount)->calculate($this->fixture([
            ['pnl' => '100'], ['pnl' => '-50'], ['pnl' => '0'],
        ]));
        $this->assertSame('3', $value->value);
        $this->assertSame(3, $value->sampleSize);
    }

    // ───────────────────────── WinRate ─────────────────────────

    public function test_win_rate_excludes_breakeven_from_numerator_and_denominator(): void
    {
        // 2 wins, 1 loss, 1 breakeven → 2 / 3 = 0.6666… ; bcdiv truncates
        // at the specified scale (4 dp). Truncation is intentional and
        // consistent with the rest of the bcmath usage in the project.
        $value = (new WinRate)->calculate($this->fixture([
            ['pnl' => '100'], ['pnl' => '50'], ['pnl' => '-30'], ['pnl' => '0'],
        ]));
        $this->assertSame('0.6666', $value->value);
        $this->assertSame(3, $value->sampleSize, 'breakeven should be excluded from sampleSize');
        $this->assertSame('pct', $value->unit);
    }

    public function test_win_rate_on_all_breakeven_is_empty(): void
    {
        $value = (new WinRate)->calculate($this->fixture([
            ['pnl' => '0'], ['pnl' => '0'],
        ]));
        $this->assertSame(0, $value->sampleSize);
        $this->assertSame('0', $value->value);
    }

    public function test_win_rate_on_empty(): void
    {
        $value = (new WinRate)->calculate(collect());
        $this->assertFalse($value->hasSamples());
    }

    // ───────────────────────── Expectancy ─────────────────────────

    public function test_expectancy_is_mean_of_realized_pnl(): void
    {
        // 100, -50, 25 → mean = 25
        $value = (new Expectancy)->calculate($this->fixture([
            ['pnl' => '100'], ['pnl' => '-50'], ['pnl' => '25'],
        ]));
        $this->assertSame('25.00', $value->value);
        $this->assertSame(3, $value->sampleSize);
        $this->assertSame('inr', $value->unit);
    }

    public function test_expectancy_excludes_null_pnl(): void
    {
        $value = (new Expectancy)->calculate($this->fixture([
            ['pnl' => '100'], ['pnl' => null], ['pnl' => '50'],
        ]));
        $this->assertSame('75.00', $value->value);
        $this->assertSame(2, $value->sampleSize);
    }

    public function test_expectancy_decimal_precision(): void
    {
        // 1/3 = 0.33...
        $value = (new Expectancy)->calculate($this->fixture([
            ['pnl' => '1'], ['pnl' => '0'], ['pnl' => '0'],
        ]));
        $this->assertSame('0.33', $value->value);
    }

    // ───────────────────────── AverageR ─────────────────────────

    public function test_average_r_skips_executions_without_r(): void
    {
        $value = (new AverageR)->calculate($this->fixture([
            ['r' => '2.0'], ['r' => '-1.0'], ['r' => null], ['r' => '1.5'],
        ]));
        // (2 + -1 + 1.5) / 3 = 0.83
        $this->assertSame('0.83', $value->value);
        $this->assertSame(3, $value->sampleSize);
        $this->assertSame('r', $value->unit);
    }

    // ───────────────────────── MedianR ─────────────────────────

    public function test_median_r_returns_middle_value(): void
    {
        $value = (new MedianR)->calculate($this->fixture([
            ['r' => '1.0'], ['r' => '-2.0'], ['r' => '3.0'], ['r' => '0.5'], ['r' => '4.0'],
        ]));
        // sorted: -2, 0.5, 1, 3, 4 → median = 1
        $this->assertSame('1.00', $value->value);
        $this->assertSame(5, $value->sampleSize);
    }

    // ───────────────────────── MaxDrawdown ─────────────────────────

    public function test_max_drawdown_on_only_winners_is_zero(): void
    {
        $value = (new MaxDrawdown)->calculate($this->fixture([
            ['pnl' => '100', 'closed_at' => '2026-05-10 10:00:00'],
            ['pnl' => '50',  'closed_at' => '2026-05-10 11:00:00'],
            ['pnl' => '25',  'closed_at' => '2026-05-10 12:00:00'],
        ]));
        $this->assertSame('0.00', $value->value);
    }

    public function test_max_drawdown_captures_worst_peak_to_trough(): void
    {
        // Cumulative: 100, 150, 80, 130, -20
        // Peak:       100, 150, 150, 150, 150
        // Drawdown:   0,   0,   70,  20,  170
        // Max DD = 170
        $value = (new MaxDrawdown)->calculate($this->fixture([
            ['pnl' => '100',  'closed_at' => '2026-05-10 10:00:00'],
            ['pnl' => '50',   'closed_at' => '2026-05-10 11:00:00'],
            ['pnl' => '-70',  'closed_at' => '2026-05-10 12:00:00'],
            ['pnl' => '50',   'closed_at' => '2026-05-10 13:00:00'],
            ['pnl' => '-150', 'closed_at' => '2026-05-10 14:00:00'],
        ]));
        $this->assertSame('170.00', $value->value);
        $this->assertSame(5, $value->sampleSize);
    }

    public function test_max_drawdown_respects_chronological_order(): void
    {
        // Same trades but shuffled — output must be identical because
        // the calculator sorts internally by closed_at.
        $shuffled = $this->fixture([
            ['pnl' => '-150', 'closed_at' => '2026-05-10 14:00:00'],
            ['pnl' => '100',  'closed_at' => '2026-05-10 10:00:00'],
            ['pnl' => '50',   'closed_at' => '2026-05-10 13:00:00'],
            ['pnl' => '50',   'closed_at' => '2026-05-10 11:00:00'],
            ['pnl' => '-70',  'closed_at' => '2026-05-10 12:00:00'],
        ]);
        $value = (new MaxDrawdown)->calculate($shuffled);
        $this->assertSame('170.00', $value->value);
    }

    // ─────────────────── AverageHoldDuration ───────────────────

    public function test_average_hold_duration_in_minutes(): void
    {
        $value = (new AverageHoldDuration)->calculate($this->fixture([
            ['opened_at' => '2026-05-10 09:00:00', 'closed_at' => '2026-05-10 09:30:00'], // 30 min
            ['opened_at' => '2026-05-10 10:00:00', 'closed_at' => '2026-05-10 10:30:00'], // 30 min
            ['opened_at' => '2026-05-10 11:00:00', 'closed_at' => '2026-05-10 12:00:00'], // 60 min
        ]));
        // mean = 40
        $this->assertSame('40.0', $value->value);
        $this->assertSame('minutes', $value->unit);
    }

    public function test_average_hold_duration_skips_unclosed_or_unopened(): void
    {
        $value = (new AverageHoldDuration)->calculate($this->fixture([
            ['opened_at' => '2026-05-10 09:00:00', 'closed_at' => '2026-05-10 09:30:00'],
            ['opened_at' => null,                  'closed_at' => '2026-05-10 11:00:00'],
            ['opened_at' => '2026-05-10 10:00:00', 'closed_at' => null],
        ]));
        $this->assertSame('30.0', $value->value);
        $this->assertSame(1, $value->sampleSize);
    }

    // ───────────────────────── Determinism ─────────────────────────

    public function test_expectancy_is_deterministic(): void
    {
        $fixture = $this->fixture([
            ['pnl' => '100'], ['pnl' => '-50'], ['pnl' => '25'], ['pnl' => '75'],
        ]);
        $first  = (new Expectancy)->calculate($fixture)->value;
        $second = (new Expectancy)->calculate($fixture)->value;
        $third  = (new Expectancy)->calculate($fixture)->value;
        $this->assertSame($first, $second);
        $this->assertSame($second, $third);
    }

    /**
     * Build an in-memory Collection<StrategyExecution> from compact
     * test specs. Sensible defaults so each spec only mentions what
     * the metric cares about.
     */
    private function fixture(array $specs): Collection
    {
        return collect($specs)->map(function (array $spec): StrategyExecution {
            return new StrategyExecution([
                'user_id'             => 1,
                'strategy_version_id' => 1,
                'symbol'              => 'NIFTY',
                'market'              => 'nse',
                'direction'           => 'long',
                'status'              => 'closed',
                'planned_at'          => CarbonImmutable::parse($spec['planned_at']  ?? '2026-05-10 09:00:00'),
                // array_key_exists (not isset) so a spec can deliberately set null.
                'opened_at'           => array_key_exists('opened_at', $spec)
                                            ? ($spec['opened_at'] === null ? null : CarbonImmutable::parse($spec['opened_at']))
                                            : CarbonImmutable::parse('2026-05-10 09:15:00'),
                'closed_at'           => array_key_exists('closed_at', $spec)
                                            ? ($spec['closed_at'] === null ? null : CarbonImmutable::parse($spec['closed_at']))
                                            : CarbonImmutable::parse('2026-05-10 15:00:00'),
                'realized_pnl'        => array_key_exists('pnl', $spec) ? $spec['pnl'] : null,
                'realized_r'          => array_key_exists('r',   $spec) ? $spec['r']   : null,
            ]);
        });
    }
}
