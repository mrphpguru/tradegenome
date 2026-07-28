<?php

namespace Tests\Unit\Domain\MarketData;

use App\Domain\MarketData\Contracts\MarketQuoteProvider;
use App\Domain\MarketData\DTOs\MarketQuote;
use App\Domain\MarketData\Providers\AbstractChainCaptureProvider;
use App\Domain\MarketData\Services\SpotReferenceResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Tests\TestCase;

/**
 * Fault isolation in AbstractChainCaptureProvider::quoteInChunks — a single slow /quotes chunk
 * (Neo sidecar cURL 28) must degrade the chain to `partial`, not discard the whole board and
 * fall over to a smaller-universe provider. Exercised directly on the batching seam so the
 * behaviour is pinned independent of the sidecar HTTP layer.
 */
class ChunkFaultIsolationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['marketdata.capture.chunk_size' => 1, 'marketdata.capture.chunk_failure_limit' => 2]);
    }

    public function test_a_transient_chunk_timeout_skips_only_that_chunk(): void
    {
        // 5 single-leg chunks; the 3rd times out, the rest come back.
        $quotes = $this->scriptedProvider([false, false, true, false, false]);
        $provider = $this->providerWith($quotes);

        $map = $provider->quote($this->legs(5));

        // 4 of 5 legs quoted — the timed-out chunk is skipped, everything else survives.
        $this->assertSame([1, 2, 4, 5], array_keys($map));
        $this->assertSame(1, $quotes->throws, 'exactly one chunk timed out');
    }

    public function test_first_chunk_timeout_rethrows_so_the_provider_loop_fails_over(): void
    {
        // Sidecar down from the start: nothing has succeeded yet, so we must NOT silently
        // return an empty chain — we rethrow so captureUnderlying fails over to the next provider.
        $provider = $this->providerWith($this->scriptedProvider([true, false, false]));

        $this->expectException(ConnectionException::class);
        $provider->quote($this->legs(3));
    }

    public function test_consecutive_failures_past_the_limit_stop_quoting_and_keep_the_partial(): void
    {
        // First chunk OK, then it wedges: chunk 2 and 3 time out (limit=2) → stop before chunk 4/5.
        $quotes = $this->scriptedProvider([false, true, true, false, false]);
        $provider = $this->providerWith($quotes);

        $map = $provider->quote($this->legs(5));

        // Kept the one good leg; stopped after 2 consecutive timeouts rather than paying for 4 and 5.
        $this->assertSame([1], array_keys($map));
        $this->assertSame(2, $quotes->throws, 'stopped at the failure limit, did not quote leg 4/5');
    }

    /** @return Collection<int, object> minimal leg stand-ins ($chunk_size=1 → one per chunk) */
    private function legs(int $n): Collection
    {
        return Collection::range(1, $n)->map(fn ($id) => (object) ['id' => $id]);
    }

    /** A quote provider that throws on the flagged calls and echoes a quote per leg otherwise. */
    private function scriptedProvider(array $throwSchedule): MarketQuoteProvider
    {
        return new class($throwSchedule) implements MarketQuoteProvider
        {
            public int $throws = 0;

            private int $call = 0;

            public function __construct(private readonly array $schedule) {}

            public function quotesFor(iterable $instruments): array
            {
                $shouldThrow = $this->schedule[$this->call++] ?? false;
                if ($shouldThrow) {
                    $this->throws++;
                    throw new ConnectionException('cURL error 28: Operation timed out');
                }

                $map = [];
                foreach ($instruments as $i) {
                    $map[$i->id] = new MarketQuote(instrumentId: $i->id, symbol: '', exchange: '',
                        token: '', ltp: 1.0, change: 0, pctChange: 0, open: 0, high: 0, low: 0,
                        close: 0, volume: 1, oi: 1, updatedAt: null);
                }

                return $map;
            }
        };
    }

    /** Concrete AbstractChainCaptureProvider that exposes the protected batching seam. */
    private function providerWith(MarketQuoteProvider $quotes): object
    {
        return new class($quotes) extends AbstractChainCaptureProvider
        {
            public function __construct(private readonly MarketQuoteProvider $q) {}

            public function source(): string
            {
                return 'kotak';
            }

            protected function quotes(): MarketQuoteProvider
            {
                return $this->q;
            }

            protected function exchangeFor(string $canonicalSegment): string
            {
                return $canonicalSegment;
            }

            /** This test exercises the leg-batching seam only; spot never enters it. */
            protected function spotResolver(): SpotReferenceResolver
            {
                return new SpotReferenceResolver([]);
            }

            /** @param  Collection<int, object>  $legs */
            public function quote(Collection $legs): array
            {
                return $this->quoteInChunks($legs);
            }
        };
    }
}
