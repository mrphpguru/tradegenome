<?php

namespace App\Domain\MarketData\Structure\Strategy\Live;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The result of evaluating a strategy's entry conditions against the latest facts. Reports how many
 * of the trader's own conditions hold under the strategy's logic — evidence, not a recommendation.
 */
final readonly class LiveEvaluation
{
    /** @param ConditionResult[] $conditions */
    public function __construct(
        public string $direction,
        public string $logic,               // all | any
        public array $conditions,
        public bool $priceHasData,
        public bool $optionHasData,
        public string $asOf,
        public ?CarbonImmutable $asOfTime = null, // the bar clock this check is anchored to (null = no data)
    ) {}

    /**
     * How current is the data behind this check, relative to the strategy's bar size. Returns
     * ['state' => live|stale|none, 'ago' => human]. A stale/none banner is the honest answer when the
     * feed hasn't produced a recent bar — a live decision on stale data is worthless.
     *
     * @return array{state:string,ago:string}
     */
    public function freshness(int $timeframeMinutes): array
    {
        if ($this->asOfTime === null) {
            return ['state' => 'none', 'ago' => 'no recent data'];
        }

        $seconds = max(0, CarbonImmutable::now()->getTimestamp() - $this->asOfTime->getTimestamp());
        $ago = $this->humanAgo($seconds);
        $state = $seconds <= max(120, $timeframeMinutes * 60 * 2) ? 'live' : 'stale';

        return ['state' => $state, 'ago' => $ago];
    }

    private function humanAgo(int $seconds): string
    {
        if ($seconds < 90) {
            return $seconds.'s ago';
        }
        if ($seconds < 5400) {
            return intdiv($seconds, 60).'m ago';
        }
        if ($seconds < 172800) {
            return intdiv($seconds, 3600).'h ago';
        }

        return intdiv($seconds, 86400).'d ago';
    }

    public function met(): int
    {
        return $this->count('met');
    }

    public function total(): int
    {
        return count($this->conditions);
    }

    /** Conditions we could actually evaluate (excludes no-data). */
    public function applicable(): int
    {
        return $this->total() - $this->count('nodata');
    }

    /**
     * The strategy's own verdict — NOT a market call. 'valid' = its entry rules are satisfied right now;
     * 'invalid' = at least one rule fails; 'incomplete' = missing data prevents a full check.
     */
    public function verdict(): string
    {
        $met = $this->met();
        $unmet = $this->count('unmet');
        $nodata = $this->count('nodata');

        if ($this->logic === 'any') {
            return $met > 0 ? 'valid' : ($nodata > 0 ? 'incomplete' : 'invalid');
        }

        // 'all'
        if ($unmet > 0) {
            return 'invalid';
        }

        return $nodata > 0 ? 'incomplete' : 'valid';
    }

    /** @return Collection<int,ConditionResult> */
    public function collection(): Collection
    {
        return collect($this->conditions);
    }

    private function count(string $status): int
    {
        return $this->collection()->where('status', $status)->count();
    }
}
