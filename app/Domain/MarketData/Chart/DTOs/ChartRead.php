<?php

namespace App\Domain\MarketData\Chart\DTOs;

/**
 * The whole chart payload for one render: base candles + volume, plus the overlay layers (empty in
 * Sprint 8). Shaped for direct JSON handoff to lightweight-charts — bars are already
 * `{time, open, high, low, close}` with epoch-second time, ascending and strictly increasing.
 */
final readonly class ChartRead
{
    /**
     * @param  array<int, array{time:int, open:float, high:float, low:float, close:float}>  $bars
     * @param  array<int, array{time:int, value:float, color:string}>  $volume
     * @param  array<int, array<string, mixed>>  $overlays  OverlaySet::toArray()[] — [] in v1
     */
    public function __construct(
        public string $instrument,
        public string $timeframe,      // '5m'
        public array $bars,
        public array $volume,
        public array $overlays,
        public ?int $lastBarTime,      // epoch seconds of the last bar (for live upserts)
        public ?string $asOf,          // 'd M H:i' IST label, or null
        public bool $hasData,
    ) {}

    public static function empty(string $instrument, string $timeframe = '5m'): self
    {
        return new self($instrument, $timeframe, [], [], [], null, null, false);
    }

    public function toArray(): array
    {
        return [
            'instrument' => $this->instrument,
            'timeframe' => $this->timeframe,
            'bars' => $this->bars,
            'volume' => $this->volume,
            'overlays' => $this->overlays,
            'lastBarTime' => $this->lastBarTime,
            'asOf' => $this->asOf,
            'hasData' => $this->hasData,
        ];
    }

    /** The tail (last N bars + overlays) for a live upsert — avoids resending the whole history. */
    public function tail(int $bars = 3): array
    {
        return [
            'bars' => array_slice($this->bars, -$bars),
            'volume' => array_slice($this->volume, -$bars),
            'overlays' => $this->overlays,
            'lastBarTime' => $this->lastBarTime,
            'asOf' => $this->asOf,
        ];
    }
}
