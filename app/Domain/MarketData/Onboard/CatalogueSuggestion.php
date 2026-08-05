<?php

namespace App\Domain\MarketData\Onboard;

/**
 * One Google-like suggestion from the broker catalogue (instrument_master staging).
 *
 * @phpstan-type ExpiryRow array{date: string, label: string, contracts: int}
 */
final class CatalogueSuggestion
{
    public const TYPE_EQUITY = 'equity';

    public const TYPE_INDEX = 'index';

    public const TYPE_COMMODITY = 'commodity';

    public const TYPE_FOREX = 'forex';

    public const TYPE_CRYPTO = 'crypto';

    /**
     * @param  list<ExpiryRow>  $futureExpiries
     * @param  list<ExpiryRow>  $optionExpiries
     */
    public function __construct(
        public readonly string $symbol,
        public readonly string $displayName,
        public readonly string $marketType,
        public readonly string $venue,
        public readonly bool $hasCash,
        public readonly bool $hasIndex,
        public readonly bool $hasContinuous,
        public readonly bool $hasFutures,
        public readonly bool $hasOptions,
        public readonly array $futureExpiries,
        public readonly array $optionExpiries,
        public readonly bool $onboardable,
        public readonly ?string $unavailableReason = null,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'symbol' => $this->symbol,
            'display_name' => $this->displayName,
            'market_type' => $this->marketType,
            'venue' => $this->venue,
            'has_cash' => $this->hasCash,
            'has_index' => $this->hasIndex,
            'has_continuous' => $this->hasContinuous,
            'has_futures' => $this->hasFutures,
            'has_options' => $this->hasOptions,
            'future_expiries' => $this->futureExpiries,
            'option_expiries' => $this->optionExpiries,
            'onboardable' => $this->onboardable,
            'unavailable_reason' => $this->unavailableReason,
        ];
    }
}
