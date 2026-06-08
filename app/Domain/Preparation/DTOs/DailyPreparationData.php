<?php

namespace App\Domain\Preparation\DTOs;

use App\Domain\Preparation\Enums\MarketBias;

final readonly class DailyPreparationData
{
    public function __construct(
        public int $userId,
        public string $prepDate,
        public ?MarketBias $marketBias = null,
        public ?int $biasConfidence = null,
        public ?array $watchlist = null,
        public ?string $newsSummary = null,
        public ?string $notes = null,
    ) {
    }

    public function toArray(): array
    {
        return [
            'user_id'         => $this->userId,
            'prep_date'       => $this->prepDate,
            'market_bias'     => $this->marketBias,
            'bias_confidence' => $this->biasConfidence,
            'watchlist'       => $this->watchlist,
            'news_summary'    => $this->newsSummary,
            'notes'           => $this->notes,
        ];
    }
}
