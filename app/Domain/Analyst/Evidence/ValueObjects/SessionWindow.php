<?php

namespace App\Domain\Analyst\Evidence\ValueObjects;

use Carbon\CarbonImmutable;

/**
 * The raw session material every observation builder shares, fetched once per compilation so six
 * builders do not each hit the warehouse. Everything here is constrained to `asOf` — nothing in a
 * SessionWindow was recorded after the moment being compiled.
 */
final readonly class SessionWindow
{
    public function __construct(
        /** @var list<array{at: CarbonImmutable, spot: float|null}> chronological, up to asOf */
        public array $spotSeries,
        /** @var array<string, array{ce_oi: int, ce_ltp: float|null, pe_oi: int, pe_ltp: float|null}> */
        public array $strikesNow,
        /** @var array<string, array{ce_oi: int, ce_ltp: float|null, pe_oi: int, pe_ltp: float|null}> */
        public array $strikesThen,
        /** @var list<array{at: CarbonImmutable, call: float|null, put: float|null, spot: float|null}> */
        public array $wallHistory,
        public ?CarbonImmutable $referenceAt,
        public ?CarbonImmutable $sessionClose,
        public DataCompleteness $completeness,
    ) {}

    public static function empty(): self
    {
        return new self([], [], [], [], null, null, DataCompleteness::none());
    }

    public function hasChain(): bool
    {
        return $this->strikesNow !== [];
    }

    public function spot(): ?float
    {
        for ($i = count($this->spotSeries) - 1; $i >= 0; $i--) {
            if ($this->spotSeries[$i]['spot'] !== null) {
                return $this->spotSeries[$i]['spot'];
            }
        }

        return null;
    }

    /** Today's realized range from the captured spot reference — the yardstick Distance uses. */
    public function todayRange(): ?float
    {
        $values = array_values(array_filter(array_column($this->spotSeries, 'spot'), fn ($v) => $v !== null));

        return $values === [] ? null : max($values) - min($values);
    }

    public function strikeKey(float $strike): string
    {
        return rtrim(rtrim(number_format($strike, 2, '.', ''), '0'), '.');
    }
}
