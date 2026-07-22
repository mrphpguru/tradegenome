<?php

namespace App\Domain\Analyst\Evidence\DTOs;

use App\Domain\Analyst\Evidence\Enums\ObservationKind;
use App\Domain\Analyst\Evidence\Observations\EvidenceObservation;
use App\Domain\Analyst\Evidence\ValueObjects\DataCompleteness;
use App\Domain\Analyst\Evidence\ValueObjects\EvidenceSubject;
use Carbon\CarbonImmutable;

/**
 * The immutable answer to "the evidence for this subject at this moment". Never updated — a newer
 * snapshot supersedes it. There is no refresh operation, only a new compilation at a new asOf.
 *
 * Holds OBSERVATIONS, not lines. Replay, Backtest, AI Coach and Journal consume snapshots and never
 * encounter an EvidenceLine.
 */
final readonly class EvidenceSnapshot
{
    public function __construct(
        public EvidenceSubject $subject,
        public CarbonImmutable $asOf,
        /** @var array<string, EvidenceObservation> keyed by ObservationKind value */
        public array $observations,
        public DataCompleteness $completeness,
        public string $evidenceVersion,
        public string $signatureVersion,
    ) {}

    public function observation(ObservationKind $kind): ?EvidenceObservation
    {
        return $this->observations[$kind->value] ?? null;
    }

    /** The tuple of observation signatures — the whole basis of materiality. */
    public function signature(): array
    {
        $out = [];
        foreach (ObservationKind::cardOrder() as $kind) {
            $out[$kind->value] = $this->observation($kind)?->signature()->toArray();
        }

        return $out;
    }

    public function toArray(): array
    {
        return [
            'subject' => $this->subject->toArray(),
            'asOf' => $this->asOf->toIso8601String(),
            'observations' => array_map(fn (EvidenceObservation $o) => $o->toArray(), $this->observations),
            'completeness' => $this->completeness->toArray(),
            'evidenceVersion' => $this->evidenceVersion,
            'signatureVersion' => $this->signatureVersion,
        ];
    }

    /**
     * Rebuild a stored snapshot. Observations are restored from their FACTS, so a snapshot read
     * under an older signatureVersion is re-signed under the current definitions — which is what
     * makes stored readings the calibration corpus (EVIDENCE_PLATFORM.md §9).
     */
    public static function fromArray(array $data): self
    {
        $observations = [];
        foreach ($data['observations'] ?? [] as $key => $payload) {
            $observations[$key] = EvidenceObservation::restore($payload);
        }

        return new self(
            EvidenceSubject::fromArray($data['subject']),
            CarbonImmutable::parse($data['asOf']),
            $observations,
            DataCompleteness::fromArray($data['completeness'] ?? []),
            $data['evidenceVersion'] ?? 'unknown',
            $data['signatureVersion'] ?? 'unknown',
        );
    }
}
