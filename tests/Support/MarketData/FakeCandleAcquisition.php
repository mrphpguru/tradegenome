<?php

namespace Tests\Support\MarketData;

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
        /** Throw a simulated provider failure on the Nth acquire() call (1-based); null = never. */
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

    public function acquire(Instrument $instrument, Granularity $granularity, TimeWindow $window): SyncCounts
    {
        $this->calls++;
        if ($this->failOnCall !== null && $this->calls === $this->failOnCall) {
            throw new \RuntimeException('simulated provider failure');
        }
        $this->windows[] = $window;

        return new SyncCounts($this->inserted + $this->updated, $this->inserted, $this->updated);
    }
}
