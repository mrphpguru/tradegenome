<?php

namespace App\Domain\Account\DTOs;

use Carbon\CarbonImmutable;

final readonly class AccountStatement
{
    /**
     * @param  list<StatementMonth>  $months  oldest first
     * @param  list<CapitalFlow>  $flows  oldest first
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
    ) {}
}
