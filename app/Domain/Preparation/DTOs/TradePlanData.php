<?php

namespace App\Domain\Preparation\DTOs;

use App\Domain\Preparation\Enums\MarketBias;
use App\Domain\Trades\Enums\Market;

final readonly class TradePlanData
{
    public function __construct(
        public int $dailyPreparationId,
        public int $userId,
        public string $symbol,
        public ?Market $market = null,
        public ?int $strategyVersionId = null,
        public ?MarketBias $bias = null,
        public ?int $conviction = null,
        public ?string $support = null,
        public ?string $resistance = null,
        public ?string $prevDayHigh = null,
        public ?string $prevDayLow = null,
        public ?string $weeklyHigh = null,
        public ?string $weeklyLow = null,
        public ?string $notes = null,
    ) {
    }

    public function toArray(): array
    {
        return [
            'daily_preparation_id' => $this->dailyPreparationId,
            'user_id'              => $this->userId,
            'symbol'               => $this->symbol,
            'market'               => $this->market,
            'strategy_version_id'  => $this->strategyVersionId,
            'bias'                 => $this->bias,
            'conviction'           => $this->conviction,
            'support'              => $this->support,
            'resistance'           => $this->resistance,
            'prev_day_high'        => $this->prevDayHigh,
            'prev_day_low'         => $this->prevDayLow,
            'weekly_high'          => $this->weeklyHigh,
            'weekly_low'           => $this->weeklyLow,
            'notes'                => $this->notes,
        ];
    }
}
