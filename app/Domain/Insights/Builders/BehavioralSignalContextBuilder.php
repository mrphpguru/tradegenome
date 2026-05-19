<?php

namespace App\Domain\Insights\Builders;

use App\Domain\Analytics\Enums\MetricKey;
use App\Domain\Analytics\Services\AnalyticsService;
use App\Domain\Behavior\Enums\BehavioralSignalStatus;
use App\Domain\Behavior\Enums\BehavioralSignalType;
use App\Domain\Behavior\Models\BehavioralSignal;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Insights\Cards\BehavioralSignalContextCard;
use App\Domain\Insights\Cards\InsightCard;

/**
 * Builds one BehavioralSignalContextCard per ACTIVE behavioral signal
 * on this execution, comparing the trader's historical with-signal
 * cohort against the without-signal cohort.
 *
 * Returns a list — typically 0–3 cards depending on how many active
 * signals fired on this execution.
 */
final class BehavioralSignalContextBuilder
{
    public const MIN_SAMPLE_SIZE = 3;

    public function __construct(
        private readonly AnalyticsService $analytics,
        private readonly BaselineFactory $baselineFactory,
    ) {
    }

    /**
     * @return list<InsightCard>
     */
    public function build(StrategyExecution $execution): array
    {
        $activeTypes = $this->activeSignalTypes($execution);
        if ($activeTypes === []) {
            return [];
        }

        $baselineRaw = $this->baselineFactory->forExecution($execution, 0);
        $correlation = $this->analytics->signalCorrelation($baselineRaw->period, $baselineRaw->scope);

        $cards = [];
        foreach ($activeTypes as $signalType) {
            $row = $correlation->row($signalType);

            if ($row === null) {
                // No baseline data at all for this signal type → still build a
                // "not enough data yet" card so the trader sees we noticed the
                // signal and just lack history to contextualise it.
                $cards[] = $this->emptyCard($execution, $signalType);
                continue;
            }

            $with    = $row->cohort->matching->metric(MetricKey::Expectancy);
            $without = $row->cohort->complement->metric(MetricKey::Expectancy);
            $withN    = $row->cohort->matching->sampleSize;
            $withoutN = $row->cohort->complement->sampleSize;

            $baseline = $this->baselineFactory->forExecution($execution, $withN + $withoutN);
            $sufficient = $row->sufficientSample
                && $with !== null
                && $without !== null;

            $label = $this->humanize($signalType);
            $observation = $sufficient
                ? 'When '.$label.' fired in your history, expectancy was '
                    .$this->signed($with->value).' vs '.$this->signed($without->value)
                    .' without it ('.$baseline->label.', n='.$withN.' with / '.$withoutN.' without).'
                : "Not enough data yet — need at least ".self::MIN_SAMPLE_SIZE
                    ." trades on each side. Currently n={$withN} with / {$withoutN} without.";

            $cards[] = new BehavioralSignalContextCard(
                title:             'When '.$label.' fires',
                observation:       $observation,
                baseline:          $baseline,
                sufficientSample:  $sufficient,
                minSampleSize:     self::MIN_SAMPLE_SIZE,
                signalType:        $signalType,
                expectancyWith:    $with    ?? \App\Domain\Analytics\DTOs\MetricValue::empty('inr'),
                expectancyWithout: $without ?? \App\Domain\Analytics\DTOs\MetricValue::empty('inr'),
            );
        }

        return $cards;
    }

    /**
     * @return list<BehavioralSignalType>
     */
    private function activeSignalTypes(StrategyExecution $execution): array
    {
        $seen = [];
        foreach ($execution->behavioralSignals as $signal) {
            if ($this->isInactive($signal->status)) {
                continue;
            }
            $seen[$signal->type->value] = $signal->type;
        }

        return array_values($seen);
    }

    private function isInactive(BehavioralSignalStatus $status): bool
    {
        return $status === BehavioralSignalStatus::Rejected
            || $status === BehavioralSignalStatus::Superseded;
    }

    private function emptyCard(StrategyExecution $execution, BehavioralSignalType $signalType): BehavioralSignalContextCard
    {
        $baseline = $this->baselineFactory->forExecution($execution, 0);
        $label = $this->humanize($signalType);

        return new BehavioralSignalContextCard(
            title:             'When '.$label.' fires',
            observation:       "Not enough data yet — no other trades on this strategy & symbol carry the {$label} signal. Close more trades to unlock this comparison.",
            baseline:          $baseline,
            sufficientSample:  false,
            minSampleSize:     self::MIN_SAMPLE_SIZE,
            signalType:        $signalType,
            expectancyWith:    \App\Domain\Analytics\DTOs\MetricValue::empty('inr'),
            expectancyWithout: \App\Domain\Analytics\DTOs\MetricValue::empty('inr'),
        );
    }

    private function humanize(BehavioralSignalType $type): string
    {
        return str_replace('_', ' ', $type->value);
    }

    /**
     * Format a decimal string with a leading sign and trimmed trailing
     * zeros for readable trader-facing observations.
     */
    private function signed(string $value): string
    {
        $trimmed = str_contains($value, '.')
            ? (rtrim(rtrim($value, '0'), '.') ?: '0')
            : $value;

        $cmp = bccomp($trimmed, '0', 8);
        $prefix = $cmp > 0 ? '+' : '';

        return $prefix.$trimmed;
    }
}
