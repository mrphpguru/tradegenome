<?php

namespace App\Domain\Analytics\DTOs;

use App\Domain\Behavior\Enums\BehavioralSignalType;
use Carbon\CarbonImmutable;

/**
 * Narrative-ready report contract for behavioral-signal cohort comparisons.
 *
 * The header carries the threshold (minSampleSize) used to compute each
 * row's sufficientSample flag, so downstream renderers can explain why a
 * delta is being suppressed. This keeps the suppression rule
 * self-documenting from the data alone.
 */
final readonly class SignalCorrelationReportResult
{
    /**
     * @param  list<SignalCorrelationReportRow>  $rows
     */
    public function __construct(
        public Period $period,
        public Scope $scope,
        public CarbonImmutable $dataAsOf,
        public int $sampleSize,
        public int $minSampleSize,
        public array $rows,
    ) {
    }

    /**
     * Rows that cleared the sample-size threshold on BOTH sides. Use this
     * helper to drive default UI rendering — the rejected rows are still
     * available on `rows` for diagnostic/programmatic consumers.
     *
     * @return list<SignalCorrelationReportRow>
     */
    public function sufficientRows(): array
    {
        return array_values(array_filter(
            $this->rows,
            fn (SignalCorrelationReportRow $r) => $r->sufficientSample,
        ));
    }

    public function row(BehavioralSignalType $type): ?SignalCorrelationReportRow
    {
        foreach ($this->rows as $row) {
            if ($row->signalType === $type) {
                return $row;
            }
        }

        return null;
    }
}
