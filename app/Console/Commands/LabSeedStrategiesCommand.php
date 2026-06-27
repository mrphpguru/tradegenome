<?php

namespace App\Console\Commands;

use App\Domain\Validation\Enums\StrategyStatus;
use App\Domain\Validation\Enums\Style;
use App\Domain\Validation\Models\StrategyDefinition;
use Illuminate\Console\Command;

/**
 * Seeds the five Strategy Validation Study example strategies (docs/strategy-lab/STRATEGY_VALIDATION_STUDY.md)
 * as global StrategyDefinition rows so the Strategy Lab demonstrates the coverage / expressibility
 * states (runnable · DSL gap · no data). Idempotent by name.
 */
class LabSeedStrategiesCommand extends Command
{
    protected $signature = 'lab:seed-strategies';

    protected $description = 'Seed the study example strategies into the Strategy Lab registry (idempotent).';

    public function handle(): int
    {
        $meta = $this->metadata();
        foreach ($this->definitions() as $def) {
            $def['metadata_json'] = $meta[$def['name']] ?? null;
            StrategyDefinition::updateOrCreate(
                ['name' => $def['name']],
                $def + ['created_by' => null, 'influencer_id' => null],
            );
            $this->line("• {$def['name']}");
        }

        $this->info('Study strategies seeded into the Strategy Lab registry.');

        return self::SUCCESS;
    }

    /**
     * Trader-facing context (thesis + the claim being validated) per strategy. Authored
     * description, not computed metrics — what the Detail page renders so a trader understands
     * what a strategy is for and what it's meant to prove.
     *
     * @return array<string, array<string, mixed>>
     */
    private function metadata(): array
    {
        return [
            'EMA Triple Trend' => [
                'claim' => ['min' => 80, 'max' => 90, 'metric' => 'win_rate'],
                'thesis' => [
                    'summary' => 'Stay long while price holds above its 5/20/50 EMAs — ride sustained up-trends and step aside when short-term momentum breaks (two closes below the fast EMA).',
                    'best' => 'Strong, sustained trending markets',
                    'worst' => 'Choppy, range-bound markets — frequent whipsaws',
                ],
            ],
            'RSI Mean-Revert' => [
                'claim' => 'High hit-rate oversold bounces',
                'thesis' => [
                    'summary' => 'Buy oversold bounces: enter as RSI(14) climbs back above 30, exit into overbought (RSI > 70) or a fixed 0.5% stop.',
                    'best' => 'Range-bound, mean-reverting markets',
                    'worst' => 'Strong, one-directional trends',
                ],
            ],
            'VWAP Reclaim' => [
                'thesis' => [
                    'summary' => 'Trade the reclaim of session VWAP — go long when price crosses back above VWAP, exit when it loses VWAP.',
                    'best' => 'Intraday rotation around fair value',
                    'worst' => 'Trendless drift or thin, illiquid sessions',
                ],
            ],
            'ORB 15m' => [
                'thesis' => [
                    'summary' => 'Break of the opening 15-minute range in the breakout direction; flat by end of session.',
                    'best' => 'High-momentum, news-driven opens',
                    'worst' => 'Inside-day / low-volatility opens',
                ],
            ],
            'NatGas Trend' => [
                'thesis' => [
                    'summary' => 'Position-trade Natural Gas up-trends with 20/50 EMA alignment and ATR-based stops and targets.',
                    'best' => 'Trending commodity regimes',
                    'worst' => 'Choppy consolidation / mean-reversion',
                ],
            ],
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function definitions(): array
    {
        return [
            [
                'name' => 'EMA Triple Trend',
                'instrument_scope' => ['NIFTY'],
                'timeframe' => 'm1',
                'style' => Style::Intraday,
                'status' => StrategyStatus::Validated,
                'ruleset' => [
                    'indicators' => [
                        'ema5' => ['fn' => 'ema', 'input' => 'close', 'period' => 5],
                        'ema20' => ['fn' => 'ema', 'input' => 'close', 'period' => 20],
                        'ema50' => ['fn' => 'ema', 'input' => 'close', 'period' => 50],
                    ],
                    'entry' => ['all' => [
                        ['left' => 'close', 'op' => 'gt', 'right' => 'ema5'],
                        ['left' => 'close', 'op' => 'gt', 'right' => 'ema20'],
                        ['left' => 'close', 'op' => 'gt', 'right' => 'ema50'],
                    ]],
                    'exit' => ['any' => [
                        ['consecutive' => ['bars' => 2, 'condition' => ['op' => 'lt', 'left' => 'close', 'right' => 'ema5']]],
                    ]],
                ],
            ],
            [
                'name' => 'RSI Mean-Revert',
                'instrument_scope' => ['NIFTY'],
                'timeframe' => 'm1',
                'style' => Style::Intraday,
                'status' => StrategyStatus::Encoded,
                'ruleset' => [
                    'indicators' => ['rsi14' => ['fn' => 'rsi', 'input' => 'close', 'period' => 14]],
                    'entry' => ['all' => [['left' => 'rsi14', 'op' => 'crosses_above', 'right' => 30]]],
                    'exit' => [
                        'signal' => ['any' => [['left' => 'rsi14', 'op' => 'crosses_above', 'right' => 70]]],
                        'stop' => ['pct' => 0.5],
                    ],
                ],
            ],
            [
                'name' => 'VWAP Reclaim',
                'instrument_scope' => ['NIFTY'],
                'timeframe' => 'm1',
                'style' => Style::Intraday,
                'status' => StrategyStatus::Encoded,
                'ruleset' => [
                    'indicators' => ['vwap' => ['fn' => 'vwap']],
                    'entry' => ['all' => [['left' => 'close', 'op' => 'crosses_above', 'right' => 'vwap']]],
                    'exit' => ['signal' => ['any' => [['left' => 'close', 'op' => 'crosses_below', 'right' => 'vwap']]]],
                ],
            ],
            [
                // Intentionally references an opening-range indicator the engine lacks — the Lab
                // must flag this as a DSL gap, not run it.
                'name' => 'ORB 15m',
                'instrument_scope' => ['NIFTY'],
                'timeframe' => 'm1',
                'style' => Style::Intraday,
                'status' => StrategyStatus::Draft,
                'ruleset' => [
                    'indicators' => [
                        'orh' => ['fn' => 'orb_high', 'window' => 15],
                        'orl' => ['fn' => 'orb_low', 'window' => 15],
                    ],
                    'entry' => ['all' => [['left' => 'close', 'op' => 'crosses_above', 'right' => 'orh']]],
                    'exit' => [
                        'signal' => ['any' => [['left' => 'close', 'op' => 'crosses_below', 'right' => 'orl']]],
                        'time' => ['bars' => 75],
                    ],
                ],
            ],
            [
                // Expressible, but no NATURALGAS candles ingested — the Lab must flag "no data".
                'name' => 'NatGas Trend',
                'instrument_scope' => ['NATURALGAS'],
                'timeframe' => 'd1',
                'style' => Style::Positional,
                'status' => StrategyStatus::Encoded,
                'ruleset' => [
                    'indicators' => [
                        'ema20' => ['fn' => 'ema', 'input' => 'close', 'period' => 20],
                        'ema50' => ['fn' => 'ema', 'input' => 'close', 'period' => 50],
                        'atr14' => ['fn' => 'atr', 'period' => 14],
                    ],
                    'entry' => ['all' => [
                        ['left' => 'close', 'op' => 'gt', 'right' => 'ema20'],
                        ['left' => 'ema20', 'op' => 'gt', 'right' => 'ema50'],
                    ]],
                    'exit' => [
                        'stop' => ['atr' => 'atr14', 'mult' => 2.0],
                        'target' => ['atr' => 'atr14', 'mult' => 3.0],
                        'time' => ['bars' => 10],
                    ],
                ],
            ],
        ];
    }
}
