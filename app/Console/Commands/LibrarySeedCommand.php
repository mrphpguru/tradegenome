<?php

namespace App\Console\Commands;

use App\Domain\Validation\Enums\Direction;
use App\Domain\Validation\Enums\StrategyStatus;
use App\Domain\Validation\Enums\Style;
use App\Domain\Validation\Library\Enums\ExecutionFamily;
use App\Domain\Validation\Library\Seeding\LibraryProfileValidator;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Process\DTOs\ProcessStep;
use App\Domain\Validation\Process\DTOs\StrategyProcess;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Seeds the launch-12 Strategy Library catalog as house StrategyDefinition rows (created_by = null)
 * carrying a `metadata_json.library` profile (docs/strategy-lab/strategy-factory/04_SEED_CATALOG.md).
 * The single writer of house catalog content (ADR-007). Idempotent by name; supersedes the older
 * lab:seed-strategies rows by reusing the same names. Every profile is validated (fail-closed).
 */
class LibrarySeedCommand extends Command
{
    protected $signature = 'library:seed';

    protected $description = 'Seed the launch-12 Strategy Library catalog (idempotent, validated).';

    public function handle(LibraryProfileValidator $validator): int
    {
        foreach ($this->definitions() as $def) {
            try {
                $validator->validate($def['name'], $def['metadata_json']['library']);
            } catch (InvalidArgumentException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }

            StrategyDefinition::updateOrCreate(
                ['name' => $def['name']],
                $def + ['created_by' => null, 'influencer_id' => null],
            );

            $this->line("• {$def['name']}  ({$def['metadata_json']['library']['family']})");
        }

        $this->info('Strategy Library catalog seeded ('.count($this->definitions()).' strategies).');

        return self::SUCCESS;
    }

    /** @return array<int,array<string,mixed>> */
    private function definitions(): array
    {
        return [
            // ── Deployable · systematic ────────────────────────────────────────────────
            [
                'name' => 'EMA 20/50 Crossover',
                'instrument_scope' => ['NIFTY'],
                'timeframe' => 'm5',
                'style' => Style::Intraday,
                'status' => StrategyStatus::Encoded,
                'ruleset' => [
                    'indicators' => [
                        'ema20' => ['fn' => 'ema', 'input' => 'close', 'period' => 20],
                        'ema50' => ['fn' => 'ema', 'input' => 'close', 'period' => 50],
                    ],
                    'entry' => ['all' => [['left' => 'ema20', 'op' => 'crosses_above', 'right' => 'ema50']]],
                    'exit' => ['signal' => ['any' => [['left' => 'ema20', 'op' => 'crosses_below', 'right' => 'ema50']]]],
                ],
                'metadata_json' => $this->meta(ExecutionFamily::SystematicSingle, 'Trend Following', 'beginner',
                    'Go long when the fast 20 EMA crosses above the slow 50 EMA; step aside on the opposite cross.',
                    best: 'Strong, sustained trending markets', worst: 'Choppy, range-bound markets',
                    tags: ['ema', 'trend', 'crossover', 'intraday'], edge: 'trend_persistence',
                    sections: [
                        'method' => [
                            'required_indicators' => ['EMA 20', 'EMA 50'],
                            'setup_rules' => ['Price and both EMAs are stacked in the trade direction', 'Avoid entering deep into an extended move'],
                            'entry_rules' => ['long' => ['EMA 20 crosses above EMA 50', 'Enter on the next candle open']],
                            'confirmation_rules' => ['Volume at or above its recent average'],
                            'filters_avoid_if' => ['Range-bound tape', 'Major news release imminent'],
                            'entry_type' => 'market', 'exit_type' => 'signal',
                        ],
                        'risk' => [
                            'stop_model' => 'structure', 'target_model' => 'rr',
                            'stop_loss' => 'Below the recent swing low (long)',
                            'target' => 'Trail the EMA 20, or a fixed 1:2 reward',
                            'trade_management' => ['At +1R move the stop to breakeven'],
                            'exit_rules' => ['EMA 20 crosses back below EMA 50', 'End-of-session square-off'],
                        ],
                        'expectation' => [
                            'common_mistakes' => ['Chasing the cross late', 'Trading it in a sideways range'],
                            'when_it_fails' => 'In chop, the two EMAs cross back and forth and whipsaw the position.',
                            'when_it_shines' => 'When a clean trend runs and the fast EMA leads price higher.',
                        ],
                        'relationships' => ['similar' => ['EMA Triple Trend', 'ATR Trailing Trend']],
                        'illustration' => [
                            'lines' => [
                                ['name' => 'EMA 20', 'color' => 'fast', 'points' => [100, 102, 104, 106, 108, 110]],
                                ['name' => 'EMA 50', 'color' => 'slow', 'points' => [105, 105, 105, 105, 105.5, 106]],
                            ],
                            'levels' => [
                                ['kind' => 'entry', 'price' => 105, 'text' => 'Enter — EMA 20 crosses above EMA 50'],
                                ['kind' => 'stop', 'price' => 101, 'text' => 'Stop — recent swing low'],
                            ],
                        ],
                    ]),
            ],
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
                'metadata_json' => $this->meta(ExecutionFamily::SystematicSingle, 'Trend Following', 'intermediate',
                    'Stay long while price holds above its 5/20/50 EMAs; exit on two closes below the fast EMA.',
                    best: 'Strong, sustained trending markets', worst: 'Choppy, range-bound markets — frequent whipsaws',
                    tags: ['ema', 'trend', 'intraday', 'nifty'], edge: 'trend_persistence',
                    sections: [
                        'method' => [
                            'required_indicators' => ['EMA 5', 'EMA 20', 'EMA 50'],
                            'setup_rules' => ['All three EMAs fanned upward', 'Price leading above the fast EMA'],
                            'entry_rules' => ['long' => ['Close above EMA 5, EMA 20 and EMA 50 together']],
                            'filters_avoid_if' => ['EMAs tangled and flat'],
                            'entry_type' => 'market', 'exit_type' => 'signal',
                        ],
                        'risk' => [
                            'stop_model' => 'structure', 'target_model' => 'trailing',
                            'stop_loss' => 'Below EMA 20',
                            'target' => 'Ride until two closes below EMA 5',
                            'trade_management' => ['Hold through minor pullbacks that respect EMA 20'],
                            'exit_rules' => ['Two consecutive closes below EMA 5'],
                        ],
                        'expectation' => [
                            'common_mistakes' => ['Exiting on the first red candle', 'Forcing it in a range'],
                            'when_it_fails' => 'When price oscillates around the EMAs with no follow-through.',
                            'when_it_shines' => 'On a sustained one-way trend day.',
                        ],
                        'relationships' => ['similar' => ['EMA 20/50 Crossover'], 'simplified_version' => 'EMA 20/50 Crossover'],
                        'illustration' => [
                            'lines' => [
                                ['name' => 'EMA 5', 'color' => 'fast', 'points' => [101, 102.5, 104, 105.5, 107, 108.5]],
                                ['name' => 'EMA 20', 'color' => 'slow', 'points' => [100, 101, 102.5, 104, 105.5, 107]],
                                ['name' => 'EMA 50', 'color' => 'trend', 'points' => [99.5, 100, 101, 102.5, 104, 105.5]],
                            ],
                            'levels' => [
                                ['kind' => 'entry', 'price' => 102, 'text' => 'Enter — price above all three EMAs'],
                            ],
                        ],
                    ]),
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
                'metadata_json' => $this->meta(ExecutionFamily::SystematicSingle, 'Mean Reversion', 'beginner',
                    'Buy oversold bounces as RSI(14) climbs back above 30; exit into overbought or a fixed stop.',
                    best: 'Range-bound, mean-reverting markets', worst: 'Strong, one-directional trends',
                    tags: ['rsi', 'mean-reversion', 'intraday'], edge: 'mean_reversion',
                    sections: [
                        'method' => [
                            'required_indicators' => ['RSI 14'],
                            'setup_rules' => ['Market is ranging, not trending', 'A visible support level nearby'],
                            'entry_rules' => ['long' => ['RSI(14) crosses back above 30']],
                            'confirmation_rules' => ['A bullish reversal candle at support'],
                            'filters_avoid_if' => ['Strong directional trend', 'RSI making lower lows'],
                            'entry_type' => 'market', 'exit_type' => 'signal',
                        ],
                        'risk' => [
                            'stop_model' => 'pct', 'target_model' => 'signal',
                            'stop_loss' => '0.5% below entry',
                            'target' => 'Exit as RSI reaches overbought (70)',
                            'exit_rules' => ['RSI crosses above 70', '0.5% stop hit'],
                        ],
                        'expectation' => [
                            'common_mistakes' => ['Buying a falling knife in a downtrend', 'Ignoring the stop'],
                            'when_it_fails' => 'In a strong trend, oversold stays oversold and the bounce never comes.',
                            'when_it_shines' => 'In a balanced range that rotates around fair value.',
                        ],
                        'relationships' => ['opposite' => ['EMA Triple Trend']],
                        'illustration' => [
                            'type' => 'oscillator',
                            'rsi' => [46, 34, 26, 24, 31, 45, 60, 72],
                            'bands' => [
                                ['level' => 70, 'kind' => 'stop', 'text' => 'Overbought (70) — exit'],
                                ['level' => 30, 'kind' => 'entry', 'text' => 'Oversold (30) — enter on cross up'],
                            ],
                        ],
                    ]),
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
                'metadata_json' => $this->meta(ExecutionFamily::SystematicSingle, 'Intraday', 'beginner',
                    'Trade the reclaim of session VWAP — long when price crosses back above it, out when it loses VWAP.',
                    best: 'Intraday rotation around fair value', worst: 'Trendless drift or thin, illiquid sessions',
                    tags: ['vwap', 'intraday', 'reclaim'], edge: 'mean_reversion',
                    sections: [
                        'method' => [
                            'required_indicators' => ['Session VWAP'],
                            'setup_rules' => ['Price returns to VWAP after trading away from it'],
                            'entry_rules' => ['long' => ['Close crosses back above VWAP']],
                            'filters_avoid_if' => ['Thin, illiquid session'],
                            'entry_type' => 'market', 'exit_type' => 'signal',
                        ],
                        'risk' => [
                            'stop_model' => 'structure', 'target_model' => 'signal',
                            'stop_loss' => 'Just below VWAP', 'target' => 'Prior swing high',
                            'exit_rules' => ['Close crosses back below VWAP'],
                        ],
                        'expectation' => [
                            'common_mistakes' => ['Fading a strong trend-day drive away from VWAP'],
                            'when_it_fails' => 'On a trend day that leaves VWAP behind and never returns.',
                            'when_it_shines' => 'On rotational days that mean-revert to VWAP.',
                        ],
                        'relationships' => ['similar' => ['VWAP Pullback']],
                        'illustration' => [
                            'candles' => [
                                ['o' => 102, 'h' => 102.5, 'l' => 99.5, 'c' => 100, 'label' => 'below VWAP'],
                                ['o' => 100, 'h' => 103, 'l' => 99.8, 'c' => 102.5, 'label' => 'reclaim'],
                                ['o' => 102.5, 'h' => 105, 'l' => 102, 'c' => 104.5, 'label' => 'continue'],
                            ],
                            'levels' => [
                                ['kind' => 'reference', 'price' => 101, 'text' => 'VWAP'],
                                ['kind' => 'entry', 'price' => 102, 'text' => 'Enter — close back above VWAP'],
                                ['kind' => 'stop', 'price' => 99.5, 'text' => 'Stop — below VWAP'],
                                ['kind' => 'target', 'price' => 106, 'text' => 'Target — prior swing high'],
                            ],
                        ],
                    ]),
            ],
            [
                'name' => 'ATR Trailing Trend',
                'instrument_scope' => ['NIFTY'],
                'timeframe' => 'm5',
                'style' => Style::Intraday,
                'status' => StrategyStatus::Encoded,
                'ruleset' => [
                    'indicators' => [
                        'ema20' => ['fn' => 'ema', 'input' => 'close', 'period' => 20],
                        'atr14' => ['fn' => 'atr', 'period' => 14],
                    ],
                    'entry' => ['all' => [['left' => 'close', 'op' => 'crosses_above', 'right' => 'ema20']]],
                    'exit' => [
                        'stop' => ['atr' => 'atr14', 'mult' => 2.0],
                        'target' => ['atr' => 'atr14', 'mult' => 3.0],
                        'time' => ['bars' => 20],
                    ],
                ],
                'metadata_json' => $this->meta(ExecutionFamily::SystematicSingle, 'Trend Following', 'intermediate',
                    'Enter on a break above the 20 EMA and manage the trade with ATR-based stop and target.',
                    best: 'Trending markets with expanding range', worst: 'Low-volatility consolidation',
                    tags: ['ema', 'atr', 'trend', 'volatility'], edge: 'trend_persistence',
                    sections: [
                        'method' => [
                            'required_indicators' => ['EMA 20', 'ATR 14'],
                            'entry_rules' => ['long' => ['Close crosses above EMA 20']],
                            'entry_type' => 'market', 'exit_type' => 'stop',
                        ],
                        'risk' => [
                            'stop_model' => 'atr', 'target_model' => 'atr',
                            'stop_loss' => '2× ATR below entry', 'target' => '3× ATR above entry',
                            'exit_rules' => ['ATR stop or target hit', 'Time-stop after 20 bars'],
                        ],
                        'expectation' => [
                            'when_it_fails' => 'In quiet conditions the ATR stop sits too wide for the move on offer.',
                            'when_it_shines' => 'When volatility expands with the trend.',
                        ],
                        'relationships' => ['similar' => ['EMA 20/50 Crossover']],
                        'illustration' => [
                            'candles' => [
                                ['o' => 100, 'h' => 101, 'l' => 99, 'c' => 100.5, 'label' => 'base'],
                                ['o' => 100.5, 'h' => 104, 'l' => 100.5, 'c' => 103.5, 'label' => 'breakout'],
                                ['o' => 103.5, 'h' => 106, 'l' => 103, 'c' => 105, 'label' => 'trend'],
                            ],
                            'levels' => [
                                ['kind' => 'reference', 'price' => 101, 'text' => 'EMA 20'],
                                ['kind' => 'entry', 'price' => 102, 'text' => 'Enter — break above EMA 20'],
                                ['kind' => 'stop', 'price' => 98, 'text' => 'Stop — 2× ATR'],
                                ['kind' => 'target', 'price' => 108, 'text' => 'Target — 3× ATR'],
                            ],
                        ],
                    ]),
            ],

            // ── Deployable · sequential (StrategyProcess) ──────────────────────────────
            [
                'name' => 'EMA-5 Rejection Short',
                'instrument_scope' => ['NIFTY'],
                'timeframe' => 'm5',
                'style' => Style::Intraday,
                'status' => StrategyStatus::Encoded,
                'ruleset' => [],
                'process_json' => $this->rejectionShortProcess(),
                'metadata_json' => $this->meta(ExecutionFamily::SequentialProcess, 'Price Action', 'advanced',
                    'Wait for price to extend above the 5 EMA, mark the first rejection candle, and short the break of its low.',
                    best: 'Intraday exhaustion after an extended push', worst: 'Strong trending days that never reject',
                    tags: ['ema', 'rejection', 'price-action', 'short'], edge: 'mean_reversion', direction: 'bear',
                    sections: [
                        'method' => [
                            'required_indicators' => ['EMA 5'],
                            'required_price_action' => ['Extension', 'Rejection candle'],
                            'setup_rules' => ['Price extended above EMA 5 with candles not touching it'],
                            'entry_rules' => ['short' => ['Mark the rejection candle', 'Enter on a red candle closing below the rejection low']],
                            'filters_avoid_if' => ['Strong up-trend that keeps holding EMA 5'],
                            'entry_type' => 'stop', 'exit_type' => 'target',
                        ],
                        'risk' => [
                            'stop_model' => 'structure', 'target_model' => 'rr',
                            'stop_loss' => 'High of the candle before entry', 'target' => '1:6 reward',
                            'trade_management' => ['Invalidate if price touches EMA 5 before entry'],
                        ],
                        'expectation' => [
                            'common_mistakes' => ['Shorting the first push instead of waiting for rejection'],
                            'when_it_fails' => 'On a persistent trend where each push holds and never rejects.',
                            'when_it_shines' => 'After an over-extended push that stalls and rolls over.',
                        ],
                        'illustration' => [
                            'candles' => [
                                ['o' => 100, 'h' => 106, 'l' => 99.5, 'c' => 105, 'label' => 'push'],
                                ['o' => 105, 'h' => 112, 'l' => 104, 'c' => 105.5, 'label' => 'rejection'],
                                ['o' => 105, 'h' => 105.5, 'l' => 101, 'c' => 101.5, 'label' => 'entry'],
                            ],
                            'levels' => [
                                ['kind' => 'stop', 'price' => 112, 'text' => 'Stop — rejection high'],
                                ['kind' => 'entry', 'price' => 104, 'text' => 'Enter — close below rejection low (target 1:6 below)'],
                            ],
                        ],
                    ]),
            ],
            [
                'name' => 'VWAP Pullback',
                'instrument_scope' => ['NIFTY'],
                'timeframe' => 'm5',
                'style' => Style::Intraday,
                'status' => StrategyStatus::Encoded,
                'ruleset' => [],
                'process_json' => $this->vwapPullbackProcess(),
                'metadata_json' => $this->meta(ExecutionFamily::SequentialProcess, 'Trend Following', 'intermediate',
                    'In an up-trend above VWAP, wait for a pullback to VWAP and enter long on the continuation candle.',
                    best: 'Trending intraday sessions holding above VWAP', worst: 'Sessions that lose VWAP and reverse',
                    tags: ['vwap', 'pullback', 'trend', 'long'], edge: 'trend_persistence',
                    sections: [
                        'method' => [
                            'required_indicators' => ['Session VWAP'],
                            'required_price_action' => ['Pullback', 'Continuation'],
                            'entry_rules' => ['long' => ['Price above VWAP', 'Pull back to VWAP', 'Enter on the continuation candle back above VWAP']],
                            'entry_type' => 'stop', 'exit_type' => 'target',
                        ],
                        'risk' => [
                            'stop_model' => 'structure', 'target_model' => 'rr',
                            'stop_loss' => 'Low of the pullback', 'target' => '1:2 reward',
                        ],
                        'expectation' => [
                            'when_it_fails' => 'When the pullback becomes a full reversal through VWAP.',
                            'when_it_shines' => 'On a trend day that keeps buying every VWAP retest.',
                        ],
                        'relationships' => ['similar' => ['VWAP Reclaim']],
                        'illustration' => [
                            'candles' => [
                                ['o' => 101, 'h' => 105, 'l' => 100.6, 'c' => 104, 'label' => 'uptrend'],
                                ['o' => 103.5, 'h' => 104, 'l' => 100, 'c' => 100.7, 'label' => 'pullback'],
                                ['o' => 100.7, 'h' => 107, 'l' => 100.6, 'c' => 106, 'label' => 'entry'],
                            ],
                            'levels' => [
                                ['kind' => 'reference', 'price' => 100.5, 'text' => 'VWAP'],
                                ['kind' => 'entry', 'price' => 106, 'text' => 'Enter — close back above VWAP'],
                                ['kind' => 'stop', 'price' => 100, 'text' => 'Stop — pullback low'],
                                ['kind' => 'target', 'price' => 112, 'text' => 'Target — 1:2'],
                            ],
                        ],
                    ]),
            ],
            [
                'name' => 'Inside Bar Breakout',
                'instrument_scope' => ['NIFTY'],
                'timeframe' => 'm5',
                'style' => Style::Intraday,
                'status' => StrategyStatus::Encoded,
                'ruleset' => [],
                'process_json' => $this->insideBarProcess(),
                'metadata_json' => $this->meta(ExecutionFamily::SequentialProcess, 'Breakout', 'beginner',
                    'Mark a mother candle, wait for an inside bar, then enter long on the break of the mother-candle high.',
                    best: 'Compression before an expansion move', worst: 'Persistent chop with no follow-through',
                    tags: ['inside-bar', 'breakout', 'price-action'], edge: 'trend_persistence',
                    sections: [
                        'method' => [
                            'required_price_action' => ['Inside bar', 'Breakout'],
                            'entry_rules' => ['long' => ['Mark the mother candle', 'Wait for an inside bar', 'Enter on the break of the mother-candle high']],
                            'entry_type' => 'stop', 'exit_type' => 'target',
                        ],
                        'risk' => [
                            'stop_model' => 'structure', 'target_model' => 'rr',
                            'stop_loss' => 'Low of the mother candle', 'target' => '1:2 reward',
                        ],
                        'expectation' => [
                            'common_mistakes' => ['Entering before the inside bar forms'],
                            'when_it_fails' => 'When the breakout has no follow-through and reverses back into the range.',
                            'when_it_shines' => 'When compression resolves into a clean expansion.',
                        ],
                        'illustration' => [
                            'candles' => [
                                ['o' => 104, 'h' => 112, 'l' => 102, 'c' => 110, 'label' => 'mother'],
                                ['o' => 108, 'h' => 110, 'l' => 104, 'c' => 106, 'label' => 'inside'],
                                ['o' => 107, 'h' => 116, 'l' => 107, 'c' => 114, 'label' => 'breakout'],
                            ],
                            'levels' => [
                                ['kind' => 'entry', 'price' => 112, 'text' => 'Enter — break of mother high'],
                                ['kind' => 'stop', 'price' => 102, 'text' => 'Stop — mother low'],
                                ['kind' => 'target', 'price' => 132, 'text' => 'Target — 1:2'],
                            ],
                        ],
                    ]),
            ],

            // ── Reference · runnable but no data ───────────────────────────────────────
            [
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
                'metadata_json' => $this->meta(ExecutionFamily::SystematicSingle, 'Trend Following', 'intermediate',
                    'Position-trade Natural Gas up-trends with 20/50 EMA alignment and ATR-based stops and targets.',
                    best: 'Trending commodity regimes', worst: 'Choppy consolidation / mean-reversion',
                    tags: ['ema', 'atr', 'commodity', 'positional'], edge: 'trend_persistence', markets: ['commodity'],
                    sections: [
                        'method' => [
                            'required_indicators' => ['EMA 20', 'EMA 50', 'ATR 14'],
                            'entry_rules' => ['long' => ['Close above EMA 20', 'EMA 20 above EMA 50']],
                            'filters_avoid_if' => ['Inventory-report day whipsaw'],
                            'entry_type' => 'market', 'exit_type' => 'stop',
                        ],
                        'risk' => [
                            'stop_model' => 'atr', 'target_model' => 'atr',
                            'stop_loss' => '2× ATR', 'target' => '3× ATR',
                            'exit_rules' => ['ATR stop / target', 'Time-stop after 10 days'],
                        ],
                        'expectation' => [
                            'when_it_fails' => 'In choppy consolidation the EMAs cross repeatedly.',
                            'when_it_shines' => 'On a seasonal commodity trend.',
                        ],
                        'illustration' => [
                            'lines' => [
                                ['name' => 'EMA 20', 'color' => 'fast', 'points' => [100, 101, 102.5, 104, 105.5, 107]],
                                ['name' => 'EMA 50', 'color' => 'slow', 'points' => [100.5, 100.5, 101, 102, 103, 104]],
                            ],
                            'levels' => [
                                ['kind' => 'entry', 'price' => 101.5, 'text' => 'Enter — EMA 20 above EMA 50'],
                                ['kind' => 'stop', 'price' => 99, 'text' => 'Stop — 2× ATR'],
                            ],
                        ],
                    ]),
            ],

            // ── Encyclopedia · not yet runnable ────────────────────────────────────────
            [
                // Systematic family, but references an opening-range indicator the engine lacks →
                // the resolver returns Encyclopedia (engine exists, this instance can't run).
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
                'metadata_json' => $this->meta(ExecutionFamily::SystematicSingle, 'Breakout', 'intermediate',
                    'Break of the opening 15-minute range in the breakout direction; flat by end of session.',
                    best: 'High-momentum, news-driven opens', worst: 'Inside-day / low-volatility opens',
                    tags: ['orb', 'breakout', 'opening-range', 'intraday'], edge: 'trend_persistence',
                    sections: [
                        'method' => [
                            'required_price_action' => ['Opening range', 'Breakout'],
                            'setup_rules' => ['Mark the high/low of the first 15 minutes (09:15–09:30)'],
                            'entry_rules' => ['long' => ['Close above the opening-range high'], 'short' => ['Close below the opening-range low']],
                            'entry_type' => 'stop', 'exit_type' => 'time',
                        ],
                        'risk' => [
                            'stop_model' => 'structure', 'target_model' => 'rr',
                            'stop_loss' => 'Other side of the opening range', 'target' => '2R or prior-day level',
                            'exit_rules' => ['Time exit near session close'],
                        ],
                        'expectation' => [
                            'when_it_fails' => 'On an inside, low-volatility open with no expansion.',
                            'when_it_shines' => 'On a momentum-driven open that trends from the range break.',
                        ],
                        'illustration' => [
                            'candles' => [
                                ['o' => 100, 'h' => 104, 'l' => 98, 'c' => 101, 'label' => 'range'],
                                ['o' => 101, 'h' => 103, 'l' => 99, 'c' => 100, 'label' => 'range'],
                                ['o' => 100, 'h' => 108, 'l' => 100, 'c' => 107, 'label' => 'breakout'],
                            ],
                            'levels' => [
                                ['kind' => 'entry', 'price' => 104, 'text' => 'Enter — break of opening-range high'],
                                ['kind' => 'stop', 'price' => 98, 'text' => 'Stop — other side of the range'],
                                ['kind' => 'target', 'price' => 116, 'text' => 'Target — 2R'],
                            ],
                        ],
                    ]),
            ],
            [
                'name' => 'Break of Structure (BOS)',
                'instrument_scope' => ['NIFTY'],
                'timeframe' => 'm5',
                'style' => Style::Intraday,
                'status' => StrategyStatus::Draft,
                'ruleset' => [],
                'metadata_json' => $this->meta(ExecutionFamily::StructureSmc, 'Smart Money Concepts', 'advanced',
                    'Trade the break of a prior swing structure in the direction of the new trend after a liquidity sweep.',
                    best: 'Clear structural trends with defined swing points', worst: 'Structureless, low-liquidity chop',
                    tags: ['smc', 'bos', 'structure', 'liquidity'], edge: 'trend_persistence',
                    sections: [
                        'method' => [
                            'required_price_action' => ['Swing structure', 'Liquidity sweep', 'Break of structure'],
                            'setup_rules' => ['Identify the most recent higher-high / lower-low structure', 'Wait for a sweep of liquidity beyond a swing point'],
                            'entry_rules' => ['long' => ['Structure breaks upward after a low sweep', 'Enter on the retest of the broken level']],
                            'entry_type' => 'limit', 'exit_type' => 'signal',
                        ],
                        'risk' => [
                            'stop_model' => 'structure', 'target_model' => 'rr',
                            'stop_loss' => 'Beyond the sweep extreme', 'target' => 'The next structural liquidity pool',
                        ],
                        'expectation' => [
                            'common_mistakes' => ['Calling a break of structure without a preceding sweep'],
                            'when_it_fails' => 'In structureless chop where swing points are ambiguous.',
                            'when_it_shines' => 'When a clean sweep precedes a decisive structural break.',
                        ],
                        'illustration' => [
                            'candles' => [
                                ['o' => 100, 'h' => 105, 'l' => 99, 'c' => 104, 'label' => 'swing high'],
                                ['o' => 104, 'h' => 104, 'l' => 100, 'c' => 100.5, 'label' => 'pullback'],
                                ['o' => 100.5, 'h' => 108, 'l' => 100.5, 'c' => 107, 'label' => 'break'],
                            ],
                            'levels' => [
                                ['kind' => 'entry', 'price' => 105, 'text' => 'Enter — break of prior swing high'],
                                ['kind' => 'stop', 'price' => 99, 'text' => 'Stop — below the sweep low'],
                                ['kind' => 'target', 'price' => 113, 'text' => 'Target — next liquidity pool'],
                            ],
                        ],
                    ]),
            ],
            [
                'name' => 'Iron Condor',
                'instrument_scope' => ['NIFTY'],
                'timeframe' => 'd1',
                'style' => Style::Options,
                'status' => StrategyStatus::Draft,
                'ruleset' => [],
                'metadata_json' => $this->meta(ExecutionFamily::OptionsMultileg, 'Options', 'advanced',
                    'Sell an out-of-the-money call spread and put spread to collect premium in a range-bound market.',
                    best: 'Low-volatility, range-bound expiries', worst: 'Sharp directional moves through a wing',
                    tags: ['options', 'iron-condor', 'premium', 'defined-risk'], edge: 'mean_reversion', markets: ['options'],
                    sections: [
                        'method' => [
                            'setup_rules' => ['Expect the underlying to stay within a range through expiry', 'Sell OTM call and put spreads of equal width'],
                            'entry_rules' => ['long' => ['Open all four legs together for a net credit']],
                            'entry_type' => 'limit', 'exit_type' => 'target',
                        ],
                        'risk' => [
                            'stop_model' => 'structure', 'target_model' => 'rr',
                            'stop_loss' => 'Defined by the spread width minus credit', 'target' => 'Retain a set fraction of the credit',
                            'trade_management' => ['Roll or close the tested side if a wing is threatened'],
                        ],
                        'expectation' => [
                            'common_mistakes' => ['Selling too close to the money for extra credit'],
                            'when_it_fails' => 'On a sharp directional move that pierces a short strike.',
                            'when_it_shines' => 'On a quiet, range-bound expiry where premium decays.',
                        ],
                        'relationships' => ['similar' => ['Iron Butterfly'], 'opposite' => ['Long Straddle']],
                        'illustration' => [
                            'type' => 'payoff',
                            'payoff' => [-70, -70, 0, 55, 55, 0, -70, -70],
                            'zone' => ['from' => 2, 'to' => 5],
                            'labels' => [
                                ['atFrac' => 0.5, 'kind' => 'target', 'text' => 'Max profit — between the short strikes'],
                                ['atFrac' => 0.04, 'kind' => 'stop', 'text' => 'Max loss'],
                                ['atFrac' => 0.96, 'kind' => 'stop', 'text' => 'Max loss'],
                            ],
                        ],
                    ]),
            ],
        ];
    }

    /**
     * Build a `metadata_json` array: the library profile (+ a compact thesis mirror for the Lab
     * Detail page). `$sections` merges the richer method/risk/expectation/relationships content.
     *
     * @param  string[]  $tags
     * @param  string[]  $markets
     * @param  array<string,mixed>  $sections
     * @return array<string,mixed>
     */
    private function meta(
        ExecutionFamily $family,
        string $category,
        string $difficulty,
        string $summary,
        string $best,
        string $worst,
        array $tags,
        string $edge,
        string $direction = 'bull',
        array $markets = ['equity'],
        array $sections = [],
    ): array {
        return [
            'thesis' => ['summary' => $summary, 'best' => $best, 'worst' => $worst],
            'library' => array_merge([
                'schema_version' => 1,
                'family' => $family->value,
                'category' => $category,
                'difficulty' => $difficulty,
                'overview' => [
                    'summary' => $summary,
                    'best_conditions' => $best,
                    'worst_conditions' => $worst,
                    'edge_type' => $edge,
                ],
                'applicability' => [
                    'markets' => $markets,
                    'regimes' => ['works' => $edge === 'trend_persistence' ? ['trending_up'] : ['range_bound'], 'avoid' => []],
                ],
                'tags' => $tags,
                'provenance' => ['authored_by' => 'house'],
            ], $sections),
        ];
    }

    /** @return array<string,mixed> */
    private function rejectionShortProcess(): array
    {
        return (new StrategyProcess(
            direction: Direction::Bear,
            instrument: 'NIFTY',
            timeframe: 'm5',
            indicators: [['name' => 'ema5', 'fn' => 'ema', 'input' => 'close', 'period' => 5]],
            steps: [
                ProcessStep::waitFor(['all' => [['left' => 'low', 'op' => 'gt', 'right' => 'ema5']]]),
                ProcessStep::mark('rej', ['all' => [['term' => 'rejection']]]),
                ProcessStep::enterWhen(['all' => [
                    ['left' => 'close', 'op' => 'lt', 'right' => 'open'],
                    ['left' => 'close', 'op' => 'lt', 'right' => 'rej.low'],
                ]]),
                ProcessStep::exit(risk: ['stop' => ['anchor' => 'previous', 'field' => 'high'], 'target' => ['r_multiple' => 6.0]]),
            ],
            reset: ['any' => [['left' => 'low', 'op' => 'lte', 'right' => 'ema5']]],
            glossary: ['rejection' => ['all' => [
                ['left' => 'upper_wick_pct', 'op' => 'gte', 'right' => 0.5],
                ['left' => 'body_pct', 'op' => 'lte', 'right' => 0.3],
            ]]],
        ))->toArray();
    }

    /** @return array<string,mixed> */
    private function vwapPullbackProcess(): array
    {
        return (new StrategyProcess(
            direction: Direction::Bull,
            instrument: 'NIFTY',
            timeframe: 'm5',
            indicators: [['name' => 'vwap', 'fn' => 'vwap', 'input' => 'close', 'period' => null]],
            steps: [
                ProcessStep::waitFor(['all' => [['left' => 'close', 'op' => 'gt', 'right' => 'vwap']]]),
                ProcessStep::mark('pullback', ['all' => [['left' => 'low', 'op' => 'lte', 'right' => 'vwap']]]),
                ProcessStep::enterWhen(['all' => [
                    ['left' => 'close', 'op' => 'gt', 'right' => 'open'],
                    ['left' => 'close', 'op' => 'gt', 'right' => 'vwap'],
                ]]),
                ProcessStep::exit(risk: ['stop' => ['anchor' => 'pullback', 'field' => 'low'], 'target' => ['r_multiple' => 2.0]]),
            ],
            reset: ['any' => [['left' => 'close', 'op' => 'lt', 'right' => 'vwap']]],
            timeoutBars: 10,
        ))->toArray();
    }

    /** @return array<string,mixed> */
    private function insideBarProcess(): array
    {
        return (new StrategyProcess(
            direction: Direction::Bull,
            instrument: 'NIFTY',
            timeframe: 'm5',
            indicators: [],
            steps: [
                ProcessStep::mark('mother', ['all' => [['left' => 'high', 'op' => 'gt', 'right' => 'previous.high']]]),
                ProcessStep::waitFor(['all' => [
                    ['left' => 'high', 'op' => 'lt', 'right' => 'mother.high'],
                    ['left' => 'low', 'op' => 'gt', 'right' => 'mother.low'],
                ]]),
                ProcessStep::enterWhen(['all' => [['left' => 'close', 'op' => 'gt', 'right' => 'mother.high']]]),
                ProcessStep::exit(risk: ['stop' => ['anchor' => 'mother', 'field' => 'low'], 'target' => ['r_multiple' => 2.0]]),
            ],
            timeoutBars: 5,
        ))->toArray();
    }
}
