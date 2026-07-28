<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Contracts\SpotQuoteStrategy;
use App\Domain\MarketData\Services\SpotReferenceResolver;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * The provider-independent-fact contract (2026-07-28). Spot is one number owned by the market, not
 * by whichever provider filled the option board — so one provider's broken symbology must never be
 * able to blank it, which is exactly what Kotak's cash-index neosymbol did to NIFTY/BANKNIFTY/SENSEX.
 */
class SpotReferenceResolverTest extends TestCase
{
    /** @param array<string, ?float> $answers provider => spot it returns (null = can't answer) */
    private function resolver(array $answers, array $order = ['smartapi', 'fyers', 'kotak'], array $unsupported = []): SpotReferenceResolver
    {
        config(['marketdata.spot.providers' => $order]);

        $strategies = [];
        foreach ($answers as $provider => $spot) {
            $strategies[] = new class($provider, $spot, in_array($provider, $unsupported, true)) implements SpotQuoteStrategy
            {
                public int $calls = 0;

                public function __construct(
                    private readonly string $provider,
                    private readonly ?float $spot,
                    private readonly bool $unsupported,
                ) {}

                public function provider(): string
                {
                    return $this->provider;
                }

                public function supports(string $canonicalSegment): bool
                {
                    return ! $this->unsupported && $canonicalSegment !== 'mcx_fo';
                }

                public function spotFor(string $underlying, string $canonicalSegment): ?float
                {
                    $this->calls++;

                    return $this->spot;
                }
            };
        }

        return new SpotReferenceResolver($strategies);
    }

    public function test_it_uses_the_highest_priority_provider_that_answers(): void
    {
        $spot = $this->resolver(['smartapi' => 24000.5, 'fyers' => 111.0, 'kotak' => 222.0])
            ->for('NIFTY', 'nse_fo');

        $this->assertSame(24000.5, $spot->value);
        $this->assertSame('smartapi', $spot->provider);
    }

    public function test_it_falls_back_when_the_primary_cannot_answer(): void
    {
        Log::spy();

        // The live prod failure shape: Kotak's index quote 502s, SmartAPI answers.
        $spot = $this->resolver(['smartapi' => null, 'fyers' => 23995.95, 'kotak' => 100.0])
            ->for('NIFTY', 'nse_fo');

        $this->assertSame(23995.95, $spot->value);
        $this->assertSame('fyers', $spot->provider);

        Log::shouldHaveReceived('warning')->once()
            ->withArgs(fn ($msg, $ctx) => $msg === 'Spot resolved by fallback provider'
                && $ctx['resolved_by'] === 'fyers' && $ctx['failed_over'] === ['smartapi']);
    }

    public function test_it_degrades_to_null_only_when_every_provider_fails(): void
    {
        Log::spy();

        $this->assertNull(
            $this->resolver(['smartapi' => null, 'fyers' => null, 'kotak' => null])->for('NIFTY', 'nse_fo')
        );

        Log::shouldHaveReceived('warning')->once()
            ->withArgs(fn ($msg, $ctx) => $msg === 'Spot unavailable from every provider');
    }

    public function test_config_drives_the_priority_order(): void
    {
        $spot = $this->resolver(
            ['smartapi' => 1.0, 'fyers' => 2.0, 'kotak' => 3.0],
            order: ['kotak', 'smartapi', 'fyers'],
        )->for('NIFTY', 'nse_fo');

        $this->assertSame('kotak', $spot->provider);
    }

    /** MCX is future-only: "no spot" is the correct answer, and it must cost zero provider calls. */
    public function test_a_segment_with_no_cash_market_short_circuits_without_calling_a_provider(): void
    {
        Log::spy();
        $resolver = $this->resolver(['smartapi' => 24000.0]);

        $this->assertNull($resolver->for('CRUDEOIL', 'mcx_fo'));

        Log::shouldNotHaveReceived('warning');
    }

    /** NIFTY captures four expiries per cycle — that must be ONE spot lookup, not four. */
    public function test_the_answer_is_memoized_per_underlying_and_segment(): void
    {
        $resolver = $this->resolver(['smartapi' => 24000.0]);

        $resolver->for('NIFTY', 'nse_fo');
        $resolver->for('NIFTY', 'nse_fo');
        $resolver->for('NIFTY', 'nse_fo');

        $strategy = (new \ReflectionProperty($resolver, 'strategies'))->getValue($resolver)[0];
        $this->assertSame(1, $strategy->calls);
    }

    public function test_priming_serves_a_provider_that_already_holds_the_spot(): void
    {
        $resolver = $this->resolver(['smartapi' => 24000.0]);
        $resolver->prime('NIFTY', 'nse_fo', 23995.95, 'fyers');

        $spot = $resolver->for('NIFTY', 'nse_fo');

        $this->assertSame(23995.95, $spot->value);
        $this->assertSame('fyers', $spot->provider);

        $strategy = (new \ReflectionProperty($resolver, 'strategies'))->getValue($resolver)[0];
        $this->assertSame(0, $strategy->calls, 'a primed spot must not trigger a provider call');
    }

    public function test_flush_drops_the_memo_so_the_next_cycle_re_resolves(): void
    {
        $resolver = $this->resolver(['smartapi' => 24000.0]);

        $resolver->for('NIFTY', 'nse_fo');
        $resolver->flush();
        $resolver->for('NIFTY', 'nse_fo');

        $strategy = (new \ReflectionProperty($resolver, 'strategies'))->getValue($resolver)[0];
        $this->assertSame(2, $strategy->calls);
    }
}
