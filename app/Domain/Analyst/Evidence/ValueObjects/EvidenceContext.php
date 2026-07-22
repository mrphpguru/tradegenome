<?php

namespace App\Domain\Analyst\Evidence\ValueObjects;

use Carbon\CarbonImmutable;

/**
 * Everything an observation builder is allowed to see. Assembled once by the compiler and handed
 * down, which is what keeps builders pure: a builder cannot reach for a clock or the warehouse
 * because it is given neither.
 */
final readonly class EvidenceContext
{
    public function __construct(
        public EvidenceSubject $subject,
        public CarbonImmutable $asOf,
        public SessionWindow $window,
        /** @var list<float> travel of the same clock window on prior expiry sessions */
        public array $priorWindowTravel = [],
    ) {}

    public function ist(CarbonImmutable $at): CarbonImmutable
    {
        return $at->setTimezone('Asia/Kolkata');
    }

    public function clockLabel(CarbonImmutable $at): string
    {
        return $this->ist($at)->format('g:i');
    }
}
