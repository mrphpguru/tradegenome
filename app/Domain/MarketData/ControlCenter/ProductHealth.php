<?php

namespace App\Domain\MarketData\ControlCenter;

use Carbon\CarbonImmutable;

/**
 * Freshness derived from the fact stores themselves, not from a status column.
 *
 * "Configured" and "actually arriving" are different questions. The control centre exists partly
 * because only the first was previously visible — a green toggle over an empty table is the exact
 * failure mode it must end.
 */
final readonly class ProductHealth
{
    public function __construct(
        public ?CarbonImmutable $lastBarAt,
        public ?CarbonImmutable $lastQuoteAt,
        private CarbonImmutable $now,
        private int $staleAfterMinutes = 3,
    ) {}

    /** healthy · stale · never — three states, because "never collected" is not "went stale". */
    public function state(): string
    {
        $latest = $this->latest();

        if ($latest === null) {
            return 'never';
        }

        return $latest->diffInMinutes($this->now) <= $this->staleAfterMinutes ? 'healthy' : 'stale';
    }

    public function latest(): ?CarbonImmutable
    {
        return collect([$this->lastBarAt, $this->lastQuoteAt])->filter()->max();
    }

    /**
     * Human freshness. Deliberately relative — an operator asks "is it current?", not "what is the
     * timestamp?", and a relative answer needs no timezone arithmetic to interpret.
     */
    public function freshness(): string
    {
        $latest = $this->latest();

        // Absolute diff against the injected reference, then an explicit suffix — Carbon's relative
        // form against a non-now reference reads "1h before", which is not what an operator means.
        return $latest === null ? 'never' : $latest->diffForHumans($this->now, true, true).' ago';
    }

    /** Tailwind dot colour for the row's status indicator. */
    public function dotClass(): string
    {
        return match ($this->state()) {
            'healthy' => 'bg-emerald-500',
            'stale' => 'bg-amber-500',
            default => 'bg-gray-300 dark:bg-gray-600',
        };
    }

    public function label(): string
    {
        return match ($this->state()) {
            'healthy' => 'Healthy',
            'stale' => 'Stale',
            default => 'No data',
        };
    }
}
