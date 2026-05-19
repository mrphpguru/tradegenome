<?php

namespace App\Domain\Insights\Cards;

use App\Domain\Analytics\DTOs\MetricValue;
use App\Domain\Insights\DTOs\BaselineDescriptor;
use App\Domain\Insights\Enums\CardKey;

/**
 * Operational-rhythm card: median seconds between opening a trade and
 * the first follow-up action (scale-in, partial exit, etc.) over the
 * last 7 days.
 *
 * NEVER characterised as "hesitation" or "speed of decision" on the
 * card itself — those framings imply judgment. The card reports the
 * rhythm; interpretation belongs to the trader.
 */
final readonly class EntryRhythmCard extends InsightCard
{
    public function __construct(
        string $title,
        string $observation,
        BaselineDescriptor $baseline,
        bool $sufficientSample,
        int $minSampleSize,
        public MetricValue $medianSeconds,
    ) {
        parent::__construct(
            key:              CardKey::EntryRhythm,
            title:            $title,
            observation:      $observation,
            baseline:         $baseline,
            sufficientSample: $sufficientSample,
            minSampleSize:    $minSampleSize,
        );
    }
}
