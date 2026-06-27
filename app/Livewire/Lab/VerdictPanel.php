<?php

namespace App\Livewire\Lab;

use App\Domain\Dataset\Enums\Granularity;
use App\Domain\Ledger\Actions\RecordVerdictAction;
use App\Domain\Ledger\Models\LearningLedgerRecord;
use App\Domain\Validation\DTOs\CostModel;
use App\Domain\Validation\DTOs\LabBacktestResult;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Services\LabBacktestService;
use App\Domain\Validation\Services\StrategyCoverageProbe;
use App\Domain\Validation\Services\ThesisVsRealityAssembler;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Livewire\Component;

/**
 * Strategy Lab — Thesis-vs-Reality panel (Phase 3A §1 surface). Renders the locked thesis graded
 * against the backtest evidence over the full candle-coverage window (default costs). Read-only,
 * derive-on-read: the pipeline is recomputed (and briefly cached) on render, nothing is persisted.
 * The verdict itself comes entirely from ThesisVsRealityAssembler — this component only sources a
 * LabBacktestResult and handles the empty states (no thesis / no data).
 */
class VerdictPanel extends Component
{
    public StrategyDefinition $strategy;

    public string $from = '';

    public string $to = '';

    public string $granularity = 'm1';

    public ?string $error = null;

    private const CACHE_TTL = 1800; // 30 min

    public function mount(StrategyDefinition $strategy, StrategyCoverageProbe $coverage): void
    {
        abort_unless($strategy->created_by === null || $strategy->created_by === auth()->id(), 403);

        $this->strategy = $strategy;
        $this->granularity = (string) ($strategy->timeframe ?: 'm1');

        $instrument = strtoupper((string) ($strategy->instrument_scope[0] ?? ''));
        $g = Granularity::tryFrom($this->granularity) ?? Granularity::M1;
        $cov = $coverage->probe($instrument, $g);
        $this->to = $cov['end'] ?? CarbonImmutable::now()->toDateString();
        $this->from = $cov['start'] ?? CarbonImmutable::now()->subDays(30)->toDateString();
    }

    public function render(LabBacktestService $service, ThesisVsRealityAssembler $assembler)
    {
        $result = $this->compute($service);
        $report = $result !== null ? $assembler->assemble($this->strategy, $result) : null;

        return view('livewire.lab.verdict-panel', [
            'report' => $report,
            'hasThesis' => $this->strategy->thesis !== null,
            'error' => $this->error,
            'recordedAt' => LearningLedgerRecord::query()
                ->where('strategy_definition_id', $this->strategy->id)
                ->value('recorded_at'),
        ]);
    }

    /**
     * Freeze the current verdict into the immutable Learning Ledger (Phase 3A §4 bridge). The
     * action is idempotent (one record per study), so a double-click is harmless.
     */
    public function recordVerdict(LabBacktestService $service, ThesisVsRealityAssembler $assembler, RecordVerdictAction $action): void
    {
        $result = $this->compute($service);
        if ($result === null) {
            return;
        }

        $action->record($this->strategy, $assembler->assemble($this->strategy, $result), $result->summary);
    }

    private function compute(LabBacktestService $service): ?LabBacktestResult
    {
        $this->error = null;

        $key = 'lab_verdict:'.implode(':', [
            $this->strategy->id, optional($this->strategy->updated_at)->timestamp,
            $this->from, $this->to, $this->granularity,
        ]);
        $raw = Cache::get($key);
        $cached = is_string($raw) ? @unserialize($raw) : null;
        if ($cached instanceof LabBacktestResult) {
            return $cached;
        }

        $g = Granularity::tryFrom($this->granularity) ?? Granularity::M1;
        try {
            $result = $service->run(
                $this->strategy,
                CarbonImmutable::parse($this->from)->startOfDay(),
                CarbonImmutable::parse($this->to)->endOfDay(),
                $g, 100000, new CostModel,
            );
            if ($result === null) {
                $this->error = 'No candle data for this instrument and window — ingest data, then run a backtest.';

                return null;
            }
            Cache::put($key, serialize($result), self::CACHE_TTL);

            return $result;
        } catch (\Throwable $e) {
            $this->error = 'Could not assemble the verdict for this configuration.';

            return null;
        }
    }
}
