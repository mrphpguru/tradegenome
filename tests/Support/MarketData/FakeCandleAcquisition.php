<?php

namespace Tests\Support\MarketData;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\MarketData\Acquisition\Contracts\CandleAcquisition;
use App\Domain\MarketData\Acquisition\DTOs\SyncCounts;
use App\Domain\MarketData\Identity\Models\Instrument;

/**
 * In-memory acquisition adapter for engine tests — records the windows it was asked for and
 * returns fixed counts, so the orchestration (windowing, checkpoints, runs, resume) can be
 * validated deterministically with no live provider. Also proves provider-agnosticism: a brand
 * new provider key plugs into the engine with zero engine changes.
 */
class FakeCandleAcquisition implements CandleAcquisition
{
    /** @var TimeWindow[] */
    public array $windows = [];

    public int $calls = 0;

    public function __construct(
        public string $key = 'fake',
        public bool $canServe = true,
        public int $inserted = 10,
        public int $updated = 0,
        /** Throw a simulated provider failure on the Nth fetch() call (1-based); null = never. */
        public ?int $failOnCall = null,
    ) {}

    public function provider(): string
    {
        return $this->key;
    }

    public function supports(Instrument $instrument, Granularity $granularity): bool
    {
        return $this->canServe;
    }

    public function fetch(Instrument $instrument, Granularity $granularity, TimeWindow $window): array
    {
        $this->calls++;
        if ($this->failOnCall !== null && $this->calls === $this->failOnCall) {
            throw new \RuntimeException('simulated provider failure');
        }
        $this->windows[] = $window;

        // Bars spaced one minute apart from the window start, so the engine's accounting sees a
        // realistic series rather than repeated identical instants (which would collapse to one).
        $bars = [];
        for ($i = 0; $i < $this->inserted + $this->updated; $i++) {
            $bars[] = new Bar(
                ts: $window->from->addMinutes($i),
                open: 100.0, high: 101.0, low: 99.0, close: 100.5, volume: 10.0, oi: null,
            );
        }

        return $bars;
    }
}
