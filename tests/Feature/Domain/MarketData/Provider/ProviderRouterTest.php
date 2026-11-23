<?php

namespace Tests\Feature\Domain\MarketData\Provider;

use App\Domain\Dataset\DTOs\Bar;
use App\Domain\Dataset\DTOs\TimeWindow;
use App\Domain\Dataset\Enums\Granularity;
use App\Domain\MarketData\Acquisition\Contracts\CandleAcquisition;
use App\Domain\MarketData\Acquisition\Services\CandleAcquisitionRegistry;
use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Provider\Health\ProviderHealthRecorder;
use App\Domain\MarketData\Provider\Limits\ProviderLimitRegistry;
use App\Domain\MarketData\Provider\Routing\ProviderRouter;
use App\Domain\MarketData\Provider\Routing\ReportsAvailability;
use App\Domain\MarketData\Provider\Routing\RoutingOutcome;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * Step 3 — one simple router: precedence order, first eligible wins, next on failure, and a record
 * of why. No scoring, no load share.
 *
 * Every adapter here is anonymous and named only by its provider key, so nothing in these tests —
 * or in the router — depends on which real vendor is involved.
 */
class ProviderRouterTest extends TestCase
{
    use RefreshDatabase;

    private int $instrumentId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->instrumentId = DB::table('instruments')->insertGetId([
            'underlying_id' => 1, 'product_id' => null, 'exchange_segment_id' => 1,
            'kind' => 'future', 'symbol' => 'X26AUGFUT', 'canonical_key' => 'NSE:X:FUT:20260825',
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** CASE 1 — primary works, so the primary is used and nothing is reported as a fallback. */
    public function test_the_first_eligible_provider_serves_the_request(): void
    {
        $result = $this->router([
            $this->adapter('alpha', bars: 3),
            $this->adapter('beta', bars: 9),
        ])->fetchCandles($this->instrument(), Granularity::M1, $this->window(), ['alpha', 'beta']);

        $this->assertTrue($result->succeeded());
        $this->assertSame('alpha', $result->usedProvider);
        $this->assertSame('alpha', $result->requestedProvider);
        $this->assertFalse($result->fellBack());
        $this->assertCount(3, $result->bars);
        $this->assertNull($result->fallbackReason());
    }

    /** CASE 2 — primary rate-limited, so the next eligible serves and the reason is recorded. */
    public function test_a_rate_limited_provider_falls_back_and_says_so(): void
    {
        // Uses real provider keys so the refusal is matched against smartapi's OWN declared
        // rate-limit signals rather than a fixture — the same path production takes.
        $result = $this->router([
            $this->adapter('smartapi', throws: new RuntimeException('Access rate exceeded for this endpoint')),
            $this->adapter('fyers', bars: 5),
        ])->fetchCandles($this->instrument(), Granularity::M1, $this->window(), ['smartapi', 'fyers']);

        $this->assertSame('fyers', $result->usedProvider);
        $this->assertSame('smartapi', $result->requestedProvider, 'the intended provider is still recorded');
        $this->assertTrue($result->fellBack());
        $this->assertStringStartsWith('rate_limited', (string) $result->fallbackReason());

        $this->assertSame(RoutingOutcome::RateLimited, $result->attempts[0]->outcome);
        $this->assertSame(RoutingOutcome::Used, $result->attempts[1]->outcome);
    }

    /** CASE 3 — a provider that reports itself unavailable is skipped without being called. */
    public function test_an_unavailable_provider_is_skipped(): void
    {
        $unavailable = $this->adapter('alpha', bars: 7, available: false);

        $result = $this->router([$unavailable, $this->adapter('beta', bars: 5)])
            ->fetchCandles($this->instrument(), Granularity::M1, $this->window(), ['alpha', 'beta']);

        $this->assertSame('beta', $result->usedProvider);
        $this->assertSame('beta', $result->requestedProvider,
            'a provider that was never askable was never the intended one');
        $this->assertFalse($result->fellBack(), 'skipping the ineligible is not a fallback');
        $this->assertSame(RoutingOutcome::Unavailable, $result->attempts[0]->outcome);
        $this->assertSame(0, $unavailable->fetchCalls, 'it must not be called');
    }

    /** CASE 4 — no identifier for this instrument, so the provider cannot address it. */
    public function test_a_provider_without_a_mapping_is_skipped(): void
    {
        $result = $this->router([
            $this->adapter('alpha', supports: false),
            $this->adapter('beta', bars: 4),
        ])->fetchCandles($this->instrument(), Granularity::M1, $this->window(), ['alpha', 'beta']);

        $this->assertSame('beta', $result->usedProvider);
        $this->assertSame(RoutingOutcome::NoMapping, $result->attempts[0]->outcome);
    }

    /** CASE 5 — the capability is explicitly unsupported, so the provider is never asked. */
    public function test_a_provider_that_does_not_support_the_capability_is_skipped(): void
    {
        DB::table('provider_capabilities')->insert([
            'provider' => 'alpha', 'venue_code' => '*', 'fact_type' => 'bars',
            'is_supported' => false, 'is_verified' => true, 'notes' => 'no history endpoint',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $alpha = $this->adapter('alpha', bars: 7);

        $result = $this->router([$alpha, $this->adapter('beta', bars: 2)])
            ->fetchCandles($this->instrument(), Granularity::M1, $this->window(), ['alpha', 'beta']);

        $this->assertSame('beta', $result->usedProvider);
        $this->assertSame(RoutingOutcome::Unsupported, $result->attempts[0]->outcome);
        $this->assertSame(0, $alpha->fetchCalls);
    }

    /** CASE 6 — everything exhausted: fail clearly, return nothing, invent nothing. */
    public function test_when_no_provider_can_serve_it_fails_clearly_without_inventing_data(): void
    {
        $result = $this->router([
            $this->adapter('alpha', throws: new RuntimeException('boom')),
            $this->adapter('beta', supports: false),
        ])->fetchCandles($this->instrument(), Granularity::M1, $this->window(), ['alpha', 'beta']);

        $this->assertFalse($result->succeeded());
        $this->assertNull($result->usedProvider);
        $this->assertSame([], $result->bars, 'no data may be invented when every source fails');
        $this->assertSame(RoutingOutcome::Failed, $result->attempts[0]->outcome);
        $this->assertSame(RoutingOutcome::NoMapping, $result->attempts[1]->outcome);
    }

    /** A provider named in precedence with no adapter registered is reported, not fatal. */
    public function test_an_unregistered_provider_key_is_recorded_and_skipped(): void
    {
        $result = $this->router([$this->adapter('beta', bars: 1)])
            ->fetchCandles($this->instrument(), Granularity::M1, $this->window(), ['ghost', 'beta']);

        $this->assertSame('beta', $result->usedProvider);
        $this->assertSame(RoutingOutcome::NoAdapter, $result->attempts[0]->outcome);
    }

    /** Absence of a capability row is UNKNOWN, not denial — only an explicit 0 blocks. */
    public function test_a_provider_with_no_capability_row_is_still_eligible(): void
    {
        $result = $this->router([$this->adapter('alpha', bars: 6)])
            ->fetchCandles($this->instrument(), Granularity::M1, $this->window(), ['alpha']);

        $this->assertSame('alpha', $result->usedProvider);
    }

    /** firstEligible picks without calling, for work that must stay on one source. */
    public function test_first_eligible_selects_without_fetching(): void
    {
        $alpha = $this->adapter('alpha', supports: false);
        $beta = $this->adapter('beta', bars: 3);

        $chosen = $this->router([$alpha, $beta])
            ->firstEligible($this->instrument(), Granularity::M1, ['alpha', 'beta']);

        $this->assertSame('beta', $chosen?->provider());
        $this->assertSame(0, $beta->fetchCalls, 'selection must not consume a request');
    }

    /** Rate-limit detection reads the provider's OWN declared signals, so no branch names a vendor. */
    public function test_rate_limit_detection_uses_declared_signals_per_provider(): void
    {
        $router = new ProviderRouter(
            new CandleAcquisitionRegistry([
                $this->adapter('alpha', throws: new RuntimeException('quota burned')),
                $this->adapter('beta', bars: 1),
            ]),
            new ProviderLimitRegistry(["alpha" => ["type" => "x", "retry_on_signals" => ["quota burned"]]]),
            new ProviderHealthRecorder(),
        );

        $result = $router->fetchCandles($this->instrument(), Granularity::M1, $this->window(), ['alpha', 'beta']);

        $this->assertSame(RoutingOutcome::RateLimited, $result->attempts[0]->outcome);
    }

    /** doc 17 Z2: a fallback never spends the last 20 % of its own budget; the intended provider is never held back. */
    public function test_a_fallback_at_80_percent_of_its_budget_is_not_asked(): void
    {
        $limits = ['alpha' => ['type' => 'x', 'limits' => ['requests_per_day' => ['value' => 100, 'source' => 'vendor_documented']]],
            'beta' => ['type' => 'x', 'limits' => ['requests_per_day' => ['value' => 100, 'source' => 'vendor_documented']]]];
        $usage = new \App\Domain\MarketData\Provider\Limits\ProviderUsage;
        \Illuminate\Support\Facades\Redis::shouldReceive('get')->andReturn('80');  // every provider: 80 requests today
        \Illuminate\Support\Facades\Redis::shouldReceive('pipeline')->andReturnNull();
        $alpha = $this->adapter('alpha', throws: new RuntimeException('down'));
        $beta = $this->adapter('beta', bars: 3);
        $router = new ProviderRouter(new CandleAcquisitionRegistry([$alpha, $beta]), new ProviderLimitRegistry($limits),
            new ProviderHealthRecorder(), $usage);

        $result = $router->fetchCandles($this->instrument(), Granularity::M1, $this->window(), ['alpha', 'beta']);

        $this->assertSame(1, $alpha->fetchCalls, 'the intended provider is asked whatever its count');
        $this->assertSame(0, $beta->fetchCalls, 'the fallback is not spent past 80 %');
        $this->assertSame(RoutingOutcome::RateLimited, $result->attempts[1]->outcome);
        $this->assertStringContainsString('own request budget', (string) $result->attempts[1]->detail);
        $this->assertSame([], $result->bars);
    }

    /** 23 Nov: the container passed null for the optional counter and the budget guard was silently off. */
    public function test_the_router_from_the_container_has_its_request_counter(): void
    {
        $router = app(ProviderRouter::class);
        $usage = (new \ReflectionProperty($router, 'usage'))->getValue($router);

        $this->assertInstanceOf(\App\Domain\MarketData\Provider\Limits\ProviderUsage::class, $usage);
        $master = app(\App\Domain\MarketData\Provider\Health\ProviderMasterReadModel::class);
        $this->assertInstanceOf(\App\Domain\MarketData\Provider\Limits\ProviderUsage::class, (new \ReflectionProperty($master, 'usage'))->getValue($master));
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────

    private function instrument(): Instrument
    {
        return Instrument::find($this->instrumentId);
    }

    private function window(): TimeWindow
    {
        return new TimeWindow(
            CarbonImmutable::parse('2026-08-06 03:45:00', 'UTC'),
            CarbonImmutable::parse('2026-08-06 05:45:00', 'UTC'),
            Granularity::M1,
        );
    }

    /** @param list<CandleAcquisition> $adapters */
    private function router(array $adapters): ProviderRouter
    {
        return new ProviderRouter(
            new CandleAcquisitionRegistry($adapters),
            new ProviderLimitRegistry((array) config("provider_limits.providers")),
            new ProviderHealthRecorder(),
        );
    }

    private function adapter(string $key, int $bars = 0, bool $supports = true, bool $available = true, ?\Throwable $throws = null): object
    {
        return new class($key, $bars, $supports, $available, $throws) implements CandleAcquisition, ReportsAvailability
        {
            public int $fetchCalls = 0;

            public function __construct(
                private string $key,
                private int $bars,
                private bool $supportsIt,
                private bool $available,
                private ?\Throwable $throws,
            ) {}

            public function provider(): string
            {
                return $this->key;
            }

            public function supports(Instrument $instrument, Granularity $granularity): bool
            {
                return $this->supportsIt;
            }

            public function isAvailable(): bool
            {
                return $this->available;
            }

            public function fetch(Instrument $instrument, Granularity $granularity, TimeWindow $window): array
            {
                $this->fetchCalls++;
                if ($this->throws !== null) {
                    throw $this->throws;
                }

                $out = [];
                for ($i = 0; $i < $this->bars; $i++) {
                    $out[] = new Bar($window->from->addMinutes($i), 100.0, 101.0, 99.0, 100.5, 10.0, null);
                }

                return $out;
            }
        };
    }
}
