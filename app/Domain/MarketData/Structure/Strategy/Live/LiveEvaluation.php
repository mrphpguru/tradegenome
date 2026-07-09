<?php

namespace App\Domain\MarketData\Structure\Strategy\Live;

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
    ) {}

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
