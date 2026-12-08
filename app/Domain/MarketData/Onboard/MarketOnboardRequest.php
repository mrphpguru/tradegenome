<?php

namespace App\Domain\MarketData\Onboard;

/**
 * Employee ticks + choices for one onboard Confirm.
 *
 * @phpstan-type StrikeMode 'atm_band'|'full_chain'
 * @phpstan-type RollMode 'monthly'|'next'
 * @phpstan-type HistoryMode 'forward'|'backfill'
 */
final class MarketOnboardRequest
{
    /**
     * @param  list<string>  $futureExpiries  Y-m-d
     * @param  list<string>  $optionExpiries  Y-m-d
     * @param  list<OptionExpiryScope>  $optionExpiryScopes  one per collected option expiry
     */
    public function __construct(
        public readonly string $symbol,
        public readonly string $displayName,
        public readonly string $marketType,
        public readonly string $venue,
        public readonly bool $cash,
        public readonly bool $index,
        public readonly bool $continuous,
        public readonly bool $futuresCurrentMonth,
        public readonly array $futureExpiries,
        public readonly bool $optionsCurrentMonth,
        public readonly array $optionExpiries,
        public readonly string $optionsRollMode = 'monthly',
        public readonly string $strikeMode = 'atm_band',
        public readonly int $strikeCount = 10,
        public readonly string $spotHistoryMode = 'forward',
        public readonly int $backfillYears = 5,
        public readonly array $optionExpiryScopes = [],
        public readonly bool $replaceExisting = false,
        // "Also store quarterly · ATM ±N" (owner, 8 Dec 2026): the current quarter's expiry, and in its last month the
        // next quarter's too, beside the expiries ticked above; any options product
        public readonly bool $optionsQuarterly = false,
        public readonly int $quarterlyBand = 20,
        // "Also store monthly · ATM ±N": this month's monthly expiry and next month's
        public readonly bool $optionsMonthly = false,
        public readonly int $monthlyBand = 20,
    ) {}

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        $roll = (string) ($data['options_roll_mode'] ?? 'monthly');
        $years = (int) ($data['backfill_years'] ?? 5);
        $strikeMode = ($data['strike_mode'] ?? 'atm_band') === 'full_chain' ? 'full_chain' : 'atm_band';
        $strikeCount = max(1, (int) ($data['strike_count'] ?? 10));
        $rolling = (bool) ($data['options_current_month'] ?? false);
        $optionExpiries = array_values(array_filter(array_map('strval', $data['option_expiries'] ?? [])));

        return new self(
            symbol: strtoupper(trim((string) ($data['symbol'] ?? ''))),
            displayName: (string) ($data['display_name'] ?? $data['symbol'] ?? ''),
            marketType: (string) ($data['market_type'] ?? CatalogueSuggestion::TYPE_EQUITY),
            venue: strtoupper((string) ($data['venue'] ?? 'NSE')),
            cash: (bool) ($data['cash'] ?? false),
            index: (bool) ($data['index'] ?? false),
            continuous: (bool) ($data['continuous'] ?? false),
            futuresCurrentMonth: (bool) ($data['futures_current_month'] ?? false),
            futureExpiries: array_values(array_filter(array_map('strval', $data['future_expiries'] ?? []))),
            optionsCurrentMonth: $rolling,
            optionExpiries: $optionExpiries,
            optionsRollMode: in_array($roll, ['monthly', 'next'], true) ? $roll : 'monthly',
            strikeMode: $strikeMode,
            strikeCount: $strikeCount,
            spotHistoryMode: ($data['spot_history_mode'] ?? 'forward') === 'backfill' ? 'backfill' : 'forward',
            // 1..5 years, clamped rather than whitelisted — the old [1, 5] whitelist silently
            // promoted a 3-year request to 5, quintupling both the fetch and the storage.
            backfillYears: max(1, min(5, $years)),
            optionExpiryScopes: self::scopes($data, $rolling, $optionExpiries, $strikeMode, $strikeCount),
            replaceExisting: (bool) ($data['replace_existing'] ?? false),
            optionsQuarterly: (bool) ($data['options_quarterly'] ?? false),
            quarterlyBand: max(1, min(100, (int) ($data['quarterly_band'] ?? 20))),
            optionsMonthly: (bool) ($data['options_monthly'] ?? false),
            monthlyBand: max(1, min(100, (int) ($data['monthly_band'] ?? 20))),
        );
    }

    /**
     * Per-expiry scopes if the wizard sent them, otherwise the legacy single scope applied to every
     * expiry — so older callers and existing tests keep their meaning.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $optionExpiries
     * @return list<OptionExpiryScope>
     */
    private static function scopes(array $data, bool $rolling, array $optionExpiries, string $strikeMode, int $strikeCount): array
    {
        $raw = $data['option_expiry_scopes'] ?? null;
        if (is_array($raw) && $raw !== []) {
            $scopes = [];
            foreach (array_values($raw) as $i => $row) {
                if (! is_array($row)) {
                    continue;
                }
                $scopes[] = OptionExpiryScope::fromArray($row + ['slot' => $i + 1]);
            }
            if ($scopes !== []) {
                return $scopes;
            }
        }

        $legacy = ['strike_mode' => $strikeMode, 'atm_band' => $strikeCount];

        if ($rolling) {
            return [OptionExpiryScope::fromArray($legacy + ['slot' => 1])];
        }

        return array_map(
            fn (string $date) => OptionExpiryScope::fromArray($legacy + ['date' => $date]),
            $optionExpiries,
        );
    }

    public function wantsAnyPackage(): bool
    {
        return $this->cash
            || $this->index
            || $this->continuous
            || $this->futuresCurrentMonth
            || $this->futureExpiries !== []
            || $this->optionsCurrentMonth
            || $this->optionExpiries !== [];
    }

    public function wantsOptions(): bool
    {
        return $this->optionsCurrentMonth || $this->optionExpiries !== [];
    }

    /** Any full-chain expiry is the heavy case, even when the other expiries are narrow. */
    public function requiresBudgetAck(): bool
    {
        if (! $this->wantsOptions()) {
            return false;
        }

        foreach ($this->optionExpiryScopes as $scope) {
            if ($scope->isFullChain()) {
                return true;
            }
        }

        return $this->optionExpiryScopes === [] && $this->strikeMode === 'full_chain';
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'symbol' => $this->symbol,
            'display_name' => $this->displayName,
            'market_type' => $this->marketType,
            'venue' => $this->venue,
            'cash' => $this->cash,
            'index' => $this->index,
            'continuous' => $this->continuous,
            'futures_current_month' => $this->futuresCurrentMonth,
            'future_expiries' => $this->futureExpiries,
            'options_current_month' => $this->optionsCurrentMonth,
            'option_expiries' => $this->optionExpiries,
            'options_roll_mode' => $this->optionsRollMode,
            'strike_mode' => $this->strikeMode,
            'strike_count' => $this->strikeCount,
            'spot_history_mode' => $this->spotHistoryMode,
            'backfill_years' => $this->backfillYears,
            'option_expiry_scopes' => array_map(fn (OptionExpiryScope $s) => $s->toArray(), $this->optionExpiryScopes),
            'replace_existing' => $this->replaceExisting,
        ];
    }
}
