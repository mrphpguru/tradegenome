<?php

namespace App\Console\Commands;

use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Validation\DTOs\CostModel;
use App\Domain\Validation\Library\Capability\CapabilityResolver;
use App\Domain\Validation\Library\Enums\LibraryTier;
use App\Domain\Validation\Library\Models\ReferenceBacktest;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Services\LabBacktestService;
use App\Domain\Validation\Services\StrategyCoverageProbe;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Computes reference backtests for every Deployable house catalog entry (docs/strategy-lab/
 * strategy-factory/04 §3, ADR-004). Runs the real LabBacktestService over the real warehouse and
 * (re)writes a reference_backtests row. This is the ONLY producer of Library performance numbers —
 * run it after `library:seed`, and again whenever the engine version or warehouse window changes.
 */
class LibraryReferenceBacktestCommand extends Command
{
    protected $signature = 'library:reference-backtest {--name= : Limit to one strategy by name}';

    protected $description = 'Compute reference backtests for Deployable Strategy Library entries (real engine, real warehouse).';

    public function handle(CapabilityResolver $resolver, StrategyCoverageProbe $probe, LabBacktestService $service): int
    {
        // House-side batch over real candles — give it headroom the web request never needs.
        ini_set('memory_limit', '1024M');

        $engineVersion = (string) config('library.reference_backtest.engine_version');
        $capital = (float) config('library.reference_backtest.capital');
        $windowDays = (int) config('library.reference_backtest.window_days', 180);
        $computed = 0;

        foreach ($this->catalog() as $strategy) {
            if ($resolver->resolve($strategy) !== LibraryTier::Deployable) {
                continue; // only Deployable entries can be reference-backtested
            }

            $instrument = strtoupper((string) ($strategy->instrument_scope[0] ?? ''));
            $granularity = Granularity::tryFrom((string) $strategy->timeframe) ?? Granularity::M1;

            $coverage = $probe->probe($instrument, $granularity);
            if ($coverage === null || $coverage['start'] === null || $coverage['end'] === null) {
                $this->warn("• {$strategy->name}: no coverage — skipped.");

                continue;
            }

            // Bound the run to a recent window within the available coverage (full m1 history is
            // too large to load). The window is also the provenance shown on the card.
            $coverageStart = CarbonImmutable::parse($coverage['start']);
            $to = CarbonImmutable::parse($coverage['end'])->addDay();
            $from = $to->subDays($windowDays);
            if ($from->lt($coverageStart)) {
                $from = $coverageStart;
            }

            $result = $service->run($strategy, $from, $to, $granularity, $capital, new CostModel);
            if ($result === null) {
                $this->warn("• {$strategy->name}: engine returned no result — skipped.");

                continue;
            }

            $s = $result->summary;
            ReferenceBacktest::updateOrCreate(
                ['strategy_definition_id' => $strategy->id, 'instrument' => $instrument, 'granularity' => $granularity->value],
                [
                    'window_from' => $from->toDateString(),
                    'window_to' => $to->toDateString(),
                    'candles_count' => (int) $coverage['points'],
                    'trades' => $s->tradeCount,
                    'metrics' => [
                        'win_rate' => $s->winRatePct !== null ? round($s->winRatePct / 100, 4) : null,
                        'profit_factor' => $s->profitFactor,
                        'max_drawdown_pct' => round($s->netMaxDrawdownPct, 2),
                        'net_return_pct' => round($s->netReturnPct, 2),
                        'expectancy_pct' => round($s->expectancyPct, 4),
                    ],
                    'engine_version' => $engineVersion,
                    'computed_at' => now(),
                ],
            );

            $this->line("• {$strategy->name}: {$s->tradeCount} trades over {$coverage['points']} candles.");
            $computed++;
        }

        $this->info("Reference backtests computed for {$computed} Deployable strategies.");

        return self::SUCCESS;
    }

    /** @return \Illuminate\Support\Collection<int,StrategyDefinition> */
    private function catalog()
    {
        return StrategyDefinition::query()
            ->whereNull('created_by')
            ->whereNotNull('metadata_json')
            ->when($this->option('name'), fn ($q, $name) => $q->where('name', $name))
            ->orderBy('name')
            ->get()
            ->filter(fn (StrategyDefinition $s) => isset($s->metadata_json['library']));
    }
}
