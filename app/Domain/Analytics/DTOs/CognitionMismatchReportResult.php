<?php

namespace App\Domain\Analytics\DTOs;

use App\Domain\Analytics\Enums\CognitionDimension;
use Carbon\CarbonImmutable;

/**
 * Narrative-ready report contract for cognition × outcome comparisons.
 *
 * Two sample-size figures are exposed:
 *   - sampleSize         : total closed executions in period
 *   - reviewedSampleSize : subset that has a current review version
 *
 * All cohort splits happen within reviewedSampleSize. Renderers must
 * surface both numbers so a viewer can see how representative the
 * reviewed subset is of the full trading activity.
 */
final readonly class CognitionMismatchReportResult
{
    /**
     * @param  list<CognitionMismatchReportRow>  $rows
     */
    public function __construct(
        public Period $period,
        public Scope $scope,
        public CarbonImmutable $dataAsOf,
        public int $sampleSize,
        public int $reviewedSampleSize,
        public int $minSampleSize,
        public array $rows,
    ) {
    }

    /**
     * @return list<CognitionMismatchReportRow>
     */
    public function sufficientRows(): array
    {
        return array_values(array_filter(
            $this->rows,
            fn (CognitionMismatchReportRow $r) => $r->sufficientSample,
        ));
    }

    /**
     * @return list<CognitionMismatchReportRow>
     */
    public function rowsForDimension(CognitionDimension $dimension): array
    {
        return array_values(array_filter(
            $this->rows,
            fn (CognitionMismatchReportRow $r) => $r->dimension === $dimension,
        ));
    }
}
