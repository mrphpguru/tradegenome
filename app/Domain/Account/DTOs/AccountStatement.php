<?php

namespace App\Domain\Account\DTOs;

use Carbon\CarbonImmutable;

final readonly class AccountStatement
{
    /**
     * @param  list<StatementMonth>  $months  oldest first
     * @param  list<CapitalFlow>  $flows  oldest first
     * @param  list<MarketSplit>  $markets  largest net loss / gain first
     * @param  list<CurvePoint>  $curve  one point per day, oldest first
     */
    public function __construct(
        public int $accountId,
        public string $name,
        public string $currency,
        public ?CarbonImmutable $since,
        public StatementSummary $summary,
        public ?BalanceCheck $check,
        public array $months,
        public array $flows,
        public bool $manual = false,
        public ?TradingSplit $split = null,
        public array $markets = [],
        public array $curve = [],
    ) {}
}
