<?php

namespace App\Domain\Analyst\Evidence\Observations;

use App\Domain\Analyst\Evidence\Enums\ObservationKind;
use App\Domain\Analyst\Evidence\Enums\ObservationState;
use App\Domain\Analyst\Evidence\ValueObjects\Provenance;
use App\Domain\Analyst\Evidence\ValueObjects\ReadingSignature;

/**
 * Minutes left, against what this same window actually travelled on prior expiry sessions. A clock
 * is not evidence; a clock beside what this window normally does is.
 *
 * Because the signature buckets minutes remaining, a reading can go stale on time alone — which is
 * correct: for an expiry seller, thirty drained minutes genuinely change the picture.
 */
final class TimeObservation extends EvidenceObservation
{
    /** Below this many prior sessions the historical comparison is stated as insufficient, never hidden. */
    public const MIN_SESSIONS = 5;

    public function __construct(
        ObservationState $state,
        Provenance $provenance,
        public readonly ?int $minutesRemaining = null,
        public readonly ?float $windowLow = null,
        public readonly ?float $windowHigh = null,
        public readonly int $sessions = 0,
        public readonly ?string $unknownReason = null,
    ) {
        parent::__construct($state, $provenance);
    }

    public function kind(): ObservationKind
    {
        return ObservationKind::Time;
    }

    public function facts(): array
    {
        return [
            'minutesRemaining' => $this->minutesRemaining,
            'windowLow' => $this->windowLow,
            'windowHigh' => $this->windowHigh,
            'sessions' => $this->sessions,
            'unknownReason' => $this->unknownReason,
        ];
    }

    public function statement(): string
    {
        if ($this->state === ObservationState::Unknown) {
            return 'Not known — '.($this->unknownReason ?? 'session hours unavailable');
        }

        $left = $this->minutesRemaining.' min left';

        if ($this->sessions < self::MIN_SESSIONS || $this->windowLow === null) {
            return sprintf('%s — not enough prior expiry sessions captured yet (n=%d, need %d)', $left, $this->sessions, self::MIN_SESSIONS);
        }

        return sprintf('%s — this window travelled %s–%s pts on the last %d expiries',
            $left, number_format($this->windowLow), number_format($this->windowHigh), $this->sessions);
    }

    /** V1: bucket of minutes remaining. */
    public function signature(): ReadingSignature
    {
        if ($this->state === ObservationState::Unknown || $this->minutesRemaining === null) {
            return ReadingSignature::unknown();
        }

        $bucket = match (true) {
            $this->minutesRemaining > 45 => 'over-45',
            $this->minutesRemaining > 30 => '30-45',
            $this->minutesRemaining > 15 => '15-30',
            $this->minutesRemaining > 5 => '5-15',
            default => 'under-5',
        };

        return new ReadingSignature($this->state, [
            'bucket' => $bucket,
            'hasHistory' => $this->sessions >= self::MIN_SESSIONS ? 'yes' : 'no',
        ]);
    }

    public static function fromFacts(ObservationState $state, array $facts, Provenance $provenance): self
    {
        return new self($state, $provenance, $facts['minutesRemaining'] ?? null, $facts['windowLow'] ?? null, $facts['windowHigh'] ?? null, (int) ($facts['sessions'] ?? 0), $facts['unknownReason'] ?? null);
    }
}
