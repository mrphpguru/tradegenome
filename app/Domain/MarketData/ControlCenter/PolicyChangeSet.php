<?php

namespace App\Domain\MarketData\ControlCenter;

use App\Domain\MarketData\MarketServices\StorageEstimator;

/**
 * A PROPOSED change to what the platform collects — computed, shown, and only then applied.
 *
 * This exists because a control plane is not a form. Every write here changes what the platform
 * does tomorrow and some changes are irreversible, so the pipeline is
 * `propose → estimate → confirm → audit → apply`, and this object is the artefact of the first two
 * steps. Nothing is written while one of these exists; it can be discarded freely.
 *
 * It carries the volume estimate BEFORE and AFTER so the operator sees the delta rather than an
 * absolute number they have no baseline for — "+63%" is a decision, "5.5M rows" is trivia.
 */
final readonly class PolicyChangeSet
{
    /**
     * @param  array<int, array{fact_type: string, before: ?array, after: ?array, verb: string}>  $changes
     * @param  array<int, PolicyWarning>  $warnings
     */
    public function __construct(
        public string $scopeType,
        public int $scopeId,
        public string $scopeLabel,
        public array $changes,
        public int $rowsBefore,
        public int $rowsAfter,
        public int $bytesBefore,
        public int $bytesAfter,
        public array $warnings,
    ) {}

    public function isEmpty(): bool
    {
        return $this->changes === [];
    }

    public function rowsDelta(): int
    {
        return $this->rowsAfter - $this->rowsBefore;
    }

    public function bytesDelta(): int
    {
        return $this->bytesAfter - $this->bytesBefore;
    }

    /** Percentage change in projected volume. Null when there was no baseline to compare against. */
    public function percentDelta(): ?int
    {
        if ($this->rowsBefore === 0) {
            return null;
        }

        return (int) round(($this->rowsAfter - $this->rowsBefore) / $this->rowsBefore * 100);
    }

    /**
     * Whether the operator must type the scope name to proceed. Reserved for changes that DESTROY
     * something unrecoverable — disabling a prospective-only fact does not pause collection, it
     * permanently forfeits data that no vendor sells and no backfill can reach.
     */
    public function requiresTypedConfirmation(): bool
    {
        return collect($this->warnings)->contains(fn (PolicyWarning $w) => $w->level === PolicyWarning::IRREVERSIBLE);
    }

    /** Whether the change pushes projected volume past the platform budget. */
    public function requiresBudgetAcknowledgement(): bool
    {
        return collect($this->warnings)->contains(fn (PolicyWarning $w) => $w->level === PolicyWarning::BUDGET);
    }

    /** A blocking warning cannot be acknowledged away — the configuration simply cannot work. */
    public function isBlocked(): bool
    {
        return collect($this->warnings)->contains(fn (PolicyWarning $w) => $w->level === PolicyWarning::BLOCKING);
    }

    public function summary(): string
    {
        $verbs = collect($this->changes)
            ->groupBy('verb')
            ->map(fn ($group, $verb) => $verb.' '.$group->pluck('fact_type')->map(fn ($f) => str_replace('_', ' ', $f))->implode(', '))
            ->values()
            ->implode(' · ');

        return $this->scopeLabel.' — '.$verbs;
    }

    public function rowsDeltaLabel(): string
    {
        $delta = $this->rowsDelta();
        $sign = $delta > 0 ? '+' : ($delta < 0 ? '−' : '');

        return $sign.StorageEstimator::humanRows(abs($delta));
    }

    public function bytesDeltaLabel(): string
    {
        $delta = $this->bytesDelta();
        $sign = $delta > 0 ? '+' : ($delta < 0 ? '−' : '');

        return $sign.StorageEstimator::humanBytes(abs($delta));
    }
}
