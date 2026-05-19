<?php

namespace App\Domain\Insights\Cards;

use App\Domain\Insights\DTOs\BaselineDescriptor;
use App\Domain\Insights\Enums\CardKey;

/**
 * Abstract base for every InsightCard. Carries the fields the shared
 * blade partial needs to render any card uniformly — title, the
 * one-sentence narrative observation, the baseline descriptor, and the
 * sufficient-sample flag with its threshold.
 *
 * Subclasses add their own type-specific extras (e.g. thisPnl,
 * baselineExpectancy). Renderers branch on `instanceof` when richer
 * type-specific rendering is needed; otherwise the shared partial
 * suffices.
 *
 * Card classes are LONG-LIVED system interfaces (see
 * docs/INSIGHT_LAYER.md §4). Add subclass properties freely; renames
 * are breaking.
 */
abstract readonly class InsightCard
{
    public function __construct(
        public CardKey $key,
        public string $title,
        public string $observation,
        public BaselineDescriptor $baseline,
        public bool $sufficientSample,
        public int $minSampleSize,
    ) {
    }
}
