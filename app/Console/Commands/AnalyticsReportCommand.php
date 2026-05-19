<?php

namespace App\Console\Commands;

use App\Domain\Analytics\DTOs\CognitionMismatchReportResult;
use App\Domain\Analytics\DTOs\ExecutionBehaviorReportResult;
use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\DTOs\SignalCorrelationReportResult;
use App\Domain\Analytics\DTOs\StrategyEvolutionReportResult;
use App\Domain\Analytics\DTOs\WorkflowFrictionReportResult;
use App\Domain\Analytics\Services\AnalyticsService;
use App\Domain\Analytics\Support\PeriodFactory;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Plain-text consumer for the analytics layer. Renders any of the five
 * AN-1 reports as console tables — no charts, no AI summaries, no
 * dashboards.
 *
 *   php artisan analytics:report --user=1 --type=behavior
 *   php artisan analytics:report --user=1 --type=signal-correlation --period=this-month
 *   php artisan analytics:report --user=1 --type=cognition --period=last-30-days
 *   php artisan analytics:report --user=1 --type=strategy-evolution --strategy=5
 *   php artisan analytics:report --user=1 --type=workflow-friction
 *
 * The CLI's job is to prove the analytics data layer end-to-end. Polish
 * (filters, colors, multi-period diff) belongs to Livewire in AN-2.
 */
class AnalyticsReportCommand extends Command
{
    protected $signature = 'analytics:report
        {--user= : User ID to scope the report to (required)}
        {--type= : One of: behavior, signal-correlation, cognition, strategy-evolution, workflow-friction}
        {--period=this-month : One of: today, this-week, this-month, this-quarter, last-30-days}
        {--strategy= : Strategy ID (required for type=strategy-evolution)}';

    protected $description = 'Render an analytics report as a plain-text table.';

    public function handle(AnalyticsService $service, PeriodFactory $periods): int
    {
        $userId = (int) $this->option('user');
        $type   = (string) $this->option('type');

        if ($userId <= 0) {
            $this->error('--user is required.');
            return self::INVALID;
        }

        $user = User::query()->find($userId);
        if ($user === null) {
            $this->error("User {$userId} not found.");
            return self::FAILURE;
        }

        $timezone = $user->timezone ?: 'Asia/Kolkata';
        $period   = $this->buildPeriod((string) $this->option('period'), $timezone, $periods);
        if ($period === null) {
            return self::INVALID;
        }

        $strategyId = $this->option('strategy') !== null ? (int) $this->option('strategy') : null;
        $scope = new Scope(userId: $userId, strategyId: $strategyId);

        $this->renderHeader($user, $period, $type);

        return match ($type) {
            'behavior'            => $this->renderBehavior($service->executionBehavior($period, $scope)),
            'signal-correlation'  => $this->renderSignalCorrelation($service->signalCorrelation($period, $scope)),
            'cognition'           => $this->renderCognition($service->cognitionMismatch($period, $scope)),
            'strategy-evolution'  => $this->renderStrategyEvolution($service->strategyEvolution($period, $scope)),
            'workflow-friction'   => $this->renderWorkflowFriction($service->workflowFriction($period, $scope)),
            default               => $this->invalidType(),
        };
    }

    private function buildPeriod(string $key, string $timezone, PeriodFactory $periods): ?Period
    {
        return match ($key) {
            'today'         => $periods->today($timezone),
            'this-week'     => $periods->thisWeek($timezone),
            'this-month'    => $periods->thisMonth($timezone),
            'this-quarter'  => $periods->thisQuarter($timezone),
            'last-30-days'  => $periods->lastNDays(30, $timezone),
            default         => $this->reportInvalidPeriod($key),
        };
    }

    private function reportInvalidPeriod(string $key): ?Period
    {
        $this->error("Unknown --period value '{$key}'. Valid: today, this-week, this-month, this-quarter, last-30-days.");
        return null;
    }

    private function invalidType(): int
    {
        $this->error("Unknown --type value. Valid: behavior, signal-correlation, cognition, strategy-evolution, workflow-friction.");
        return self::INVALID;
    }

    private function renderHeader(User $user, Period $period, string $type): void
    {
        $this->info("Analytics report — {$type}");
        $this->line("  user:   {$user->id} ({$user->email})");
        $this->line("  period: {$period->label} [".$period->start->toIso8601String().' → '.$period->end->toIso8601String().')');
        $this->newLine();
    }

    private function renderBehavior(ExecutionBehaviorReportResult $r): int
    {
        $this->line("Sample size: {$r->sampleSize} closed executions.");
        $this->line('Data as of: '.$r->dataAsOf->toIso8601String());
        $this->newLine();

        $rows = array_map(fn ($row) => [
            $row->label,
            $row->value->value,
            $row->value->unit ?? '',
            (string) $row->value->sampleSize,
        ], $r->rows);

        $this->table(['Metric', 'Value', 'Unit', 'Samples'], $rows);
        return self::SUCCESS;
    }

    private function renderSignalCorrelation(SignalCorrelationReportResult $r): int
    {
        $this->line("Sample size: {$r->sampleSize} closed executions. Suppression threshold: {$r->minSampleSize} on both sides.");
        $this->line('Data as of: '.$r->dataAsOf->toIso8601String());
        $this->newLine();

        if ($r->rows === []) {
            $this->line('No behavioral signals present in this period.');
            return self::SUCCESS;
        }

        $rows = [];
        foreach ($r->rows as $row) {
            $expectancyMatch = $row->cohort->matching->metric(\App\Domain\Analytics\Enums\MetricKey::Expectancy);
            $expectancyComp  = $row->cohort->complement->metric(\App\Domain\Analytics\Enums\MetricKey::Expectancy);
            $delta = $row->cohort->delta[\App\Domain\Analytics\Enums\MetricKey::Expectancy->value] ?? null;
            $rows[] = [
                $row->label,
                $row->cohort->matching->sampleSize,
                $row->cohort->complement->sampleSize,
                $expectancyMatch?->value ?? '—',
                $expectancyComp?->value  ?? '—',
                $delta?->value ?? '—',
                $row->sufficientSample ? 'yes' : 'NO',
            ];
        }

        $this->table(
            ['Signal', 'Match n', 'Compl n', 'Expectancy (match)', 'Expectancy (compl)', 'Δ Expectancy', 'Sufficient?'],
            $rows,
        );
        return self::SUCCESS;
    }

    private function renderCognition(CognitionMismatchReportResult $r): int
    {
        $this->line("Sample size: {$r->sampleSize} closed executions, {$r->reviewedSampleSize} reviewed. Suppression threshold: {$r->minSampleSize}.");
        $this->line('Data as of: '.$r->dataAsOf->toIso8601String());
        $this->newLine();

        $rows = [];
        foreach ($r->rows as $row) {
            $expectancyMatch = $row->cohort->matching->metric(\App\Domain\Analytics\Enums\MetricKey::Expectancy);
            $expectancyComp  = $row->cohort->complement->metric(\App\Domain\Analytics\Enums\MetricKey::Expectancy);
            $delta = $row->cohort->delta[\App\Domain\Analytics\Enums\MetricKey::Expectancy->value] ?? null;
            $rows[] = [
                $row->dimension->value,
                $row->bucketKey,
                $row->cohort->matching->sampleSize,
                $row->cohort->complement->sampleSize,
                $expectancyMatch?->value ?? '—',
                $expectancyComp?->value  ?? '—',
                $delta?->value ?? '—',
                $row->sufficientSample ? 'yes' : 'NO',
            ];
        }

        $this->table(
            ['Dimension', 'Bucket', 'Match n', 'Compl n', 'Expectancy (match)', 'Expectancy (compl)', 'Δ Expectancy', 'Sufficient?'],
            $rows,
        );
        return self::SUCCESS;
    }

    private function renderStrategyEvolution(StrategyEvolutionReportResult $r): int
    {
        $this->line("Strategy: {$r->strategyName} (id {$r->strategyId})");
        $this->line("Sample size: {$r->sampleSize} closed executions across versions in period.");
        $this->line('Data as of: '.$r->dataAsOf->toIso8601String());
        $this->newLine();

        $rows = [];
        foreach ($r->rows as $row) {
            $expectancy = $row->metric(\App\Domain\Analytics\Enums\MetricKey::Expectancy);
            $winRate    = $row->metric(\App\Domain\Analytics\Enums\MetricKey::WinRate);
            $disc       = $row->metric(\App\Domain\Analytics\Enums\MetricKey::AverageDisciplineScore);
            $deltaExp   = $row->delta(\App\Domain\Analytics\Enums\MetricKey::Expectancy);
            $rows[] = [
                $row->label,
                $row->sampleSize,
                $expectancy?->value ?? '—',
                $winRate?->value    ?? '—',
                $disc?->value       ?? '—',
                $deltaExp?->value   ?? '—',
            ];
        }

        $this->table(['Version', 'n', 'Expectancy', 'Win rate', 'Avg discipline', 'Δ Expectancy vs prior'], $rows);
        return self::SUCCESS;
    }

    private function renderWorkflowFriction(WorkflowFrictionReportResult $r): int
    {
        $this->line("Total workflow events in period: {$r->totalEvents}.");
        $this->line('Data as of: '.$r->dataAsOf->toIso8601String());
        $this->newLine();

        $rows = array_map(fn ($row) => [
            $row->label,
            $row->value->value,
            $row->value->unit ?? '',
            (string) $row->value->sampleSize,
        ], $r->rows);

        $this->table(['Metric', 'Value', 'Unit', 'Samples'], $rows);
        return self::SUCCESS;
    }
}
