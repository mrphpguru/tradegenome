<?php

namespace App\Domain\Analyst\Evidence\Services;

use App\Domain\Analyst\Evidence\Contracts\EvidenceQuery;
use App\Domain\Analyst\Evidence\Contracts\EvidenceWarehouse;
use App\Domain\Analyst\Evidence\Contracts\ObservationBuilder;
use App\Domain\Analyst\Evidence\DTOs\EvidenceSnapshot;
use App\Domain\Analyst\Evidence\Enums\ObservationKind;
use App\Domain\Analyst\Evidence\ValueObjects\DataCompleteness;
use App\Domain\Analyst\Evidence\ValueObjects\EvidenceSubject;
use Carbon\CarbonImmutable;

/**
 * Compiles the evidence for a subject at a moment.
 *
 * PURE AND TIME-PARAMETERISED — this class and everything below it must never read a clock. `asOf`
 * is supplied by the caller and the warehouse returns only material recorded at or before it. That
 * single constraint is what makes Replay, Backtest, AI Review and execution stamping the same code
 * path as the live card. See EVIDENCE_PLATFORM.md.
 */
final class EvidenceCompiler implements EvidenceQuery
{
    /** What the trader was SHOWN. Bump when facts or statements change. */
    public const EVIDENCE_VERSION = 'v1';

    /** What counts as MATERIAL. Bump on calibration — does not change a word the trader saw. */
    public const SIGNATURE_VERSION = 'v1';

    /** @param  iterable<ObservationBuilder>  $builders */
    public function __construct(
        private readonly EvidenceWarehouse $warehouse,
        private readonly iterable $builders,
    ) {}

    public function for(EvidenceSubject $subject, CarbonImmutable $asOf): EvidenceSnapshot
    {
        $context = $this->warehouse->contextFor($subject, $asOf);

        $observations = [];
        $completeness = [];

        foreach ($this->builders as $builder) {
            $observation = $builder->build($context);
            $observations[$observation->kind()->value] = $observation;
            $completeness[] = $observation->provenance->completeness;
        }

        // Render in card order regardless of builder registration order.
        $ordered = [];
        foreach (ObservationKind::cardOrder() as $kind) {
            if (isset($observations[$kind->value])) {
                $ordered[$kind->value] = $observations[$kind->value];
            }
        }

        return new EvidenceSnapshot(
            subject: $subject,
            asOf: $asOf,
            observations: $ordered,
            completeness: $completeness === [] ? DataCompleteness::none() : DataCompleteness::worstOf(...$completeness),
            evidenceVersion: self::EVIDENCE_VERSION,
            signatureVersion: self::SIGNATURE_VERSION,
        );
    }
}
