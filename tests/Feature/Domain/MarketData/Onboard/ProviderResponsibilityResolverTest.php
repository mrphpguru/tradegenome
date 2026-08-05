<?php

namespace Tests\Feature\Domain\MarketData\Onboard;

use App\Domain\MarketData\Onboard\ProviderResponsibilityResolver as Resolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ProviderResponsibilityResolverTest extends TestCase
{
    use RefreshDatabase;

    private int $cashProduct;

    private int $futProduct;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('marketdata.provider_roster', [
            ['provider' => 'kotak', 'label' => 'Kotak Neo', 'lane' => 'collection'],
            ['provider' => 'smartapi', 'label' => 'SmartAPI', 'lane' => 'collection'],
            ['provider' => 'fyers', 'label' => 'Fyers', 'lane' => 'collection'],
            ['provider' => 'twelvedata', 'label' => 'TwelveData', 'lane' => 'forex'],
        ]);

        DB::table('provider_capabilities')->insert([
            $this->capability('smartapi', 'bars', true),
            $this->capability('kotak', 'bars', false, 'no historical candle endpoint exists'),
            $this->capability('fyers', 'bars', true),
        ]);

        $this->cashProduct = 1;
        $this->futProduct = 2;

        // Cash: a single instrument, so its broker token is unambiguous.
        $this->map($this->instrument($this->cashProduct, 'RELIANCE'), 'smartapi', '2885');
        $this->map($this->instrument($this->futProduct, 'RELIANCE26AUGFUT'), 'smartapi', '5501');
        $this->map($this->instrument($this->futProduct, 'RELIANCE26SEPFUT'), 'smartapi', '5502');
    }

    public function test_the_first_capable_and_mapped_provider_owns_the_package(): void
    {
        $lines = $this->resolve([
            ['product_id' => $this->cashProduct, 'fact_type' => 'bars', 'precedence' => ['kotak', 'smartapi', 'fyers']],
        ]);

        $this->assertSame(Resolver::ROLE_PRIMARY, $lines['smartapi']['role']);
        $this->assertSame(['bars'], $lines['smartapi']['facts']);
        $this->assertSame('2885', $lines['smartapi']['token']);
    }

    /** Kotak leads the precedence but cannot serve bars — that must read as blocked, not as owner. */
    public function test_a_provider_that_cannot_serve_the_fact_is_reported_unavailable(): void
    {
        $lines = $this->resolve([
            ['product_id' => $this->cashProduct, 'fact_type' => 'bars', 'precedence' => ['kotak', 'smartapi']],
        ]);

        $this->assertSame(Resolver::ROLE_UNAVAILABLE, $lines['kotak']['role']);
        $this->assertSame('no historical candle endpoint exists', $lines['kotak']['note']);
        $this->assertSame([], $lines['kotak']['facts']);
    }

    public function test_a_capable_provider_further_down_the_list_is_a_fallback(): void
    {
        $this->map($this->instrument($this->cashProduct, 'RELIANCE-FY'), 'fyers', 'NSE:RELIANCE-EQ');

        $lines = $this->resolve([
            ['product_id' => $this->cashProduct, 'fact_type' => 'bars', 'precedence' => ['smartapi', 'fyers']],
        ]);

        $this->assertSame(Resolver::ROLE_PRIMARY, $lines['smartapi']['role']);
        $this->assertSame(Resolver::ROLE_FALLBACK, $lines['fyers']['role']);
        $this->assertSame('NSE:RELIANCE-EQ', $lines['fyers']['token']);
    }

    public function test_a_provider_without_a_token_is_unmapped(): void
    {
        $lines = $this->resolve([
            ['product_id' => $this->cashProduct, 'fact_type' => 'bars', 'precedence' => ['smartapi', 'fyers']],
        ]);

        $this->assertSame(Resolver::ROLE_UNMAPPED, $lines['fyers']['role']);
        $this->assertSame(0, $lines['fyers']['mapped']);
        $this->assertNull($lines['fyers']['token']);
    }

    /** Forex runs its own acquisition path, so TwelveData can never own an equity package. */
    public function test_a_provider_on_another_lane_never_owns_a_package(): void
    {
        $lines = $this->resolve([
            ['product_id' => $this->cashProduct, 'fact_type' => 'bars', 'precedence' => ['twelvedata', 'smartapi']],
        ]);

        $this->assertSame(Resolver::ROLE_OTHER_LANE, $lines['twelvedata']['role']);
        $this->assertSame('forex pipeline only', $lines['twelvedata']['note']);
        $this->assertSame(Resolver::ROLE_PRIMARY, $lines['smartapi']['role']);
    }

    /** `quotes` has no capability rows at all; unknown must not read as "cannot serve". */
    public function test_a_fact_with_no_declared_capability_is_not_treated_as_blocked(): void
    {
        $this->map($this->instrument($this->cashProduct, 'RELIANCE-K'), 'kotak', 'K-2885');

        $lines = $this->resolve([
            ['product_id' => $this->cashProduct, 'fact_type' => 'quotes', 'precedence' => ['kotak', 'smartapi']],
        ]);

        $this->assertSame(Resolver::ROLE_PRIMARY, $lines['kotak']['role']);
        $this->assertSame(['quotes'], $lines['kotak']['facts']);
    }

    /**
     * Chain capture is assigned per SESSION, not per instrument — it pulls a whole board by
     * underlying and holds no per-leg token. Resolving it the futures way answered "nobody" for
     * every option package, which is why a healthily-capturing NATURALGAS read "no provider".
     */
    public function test_an_option_chain_package_resolves_its_provider_from_the_capture_session(): void
    {
        config()->set('marketdata.capture.session_providers', ['mcx' => 'smartapi', 'nse' => 'kotak']);
        $policyId = $this->chainPolicy('mcx');

        $lines = $this->resolve([
            ['policy_id' => $policyId, 'product_id' => $this->futProduct, 'fact_type' => 'option_chain', 'precedence' => ['kotak', 'smartapi', 'fyers']],
        ]);

        // smartapi owns it because the mcx session is assigned to smartapi — NOT because kotak
        // leads the precedence, and NOT because anyone maps the option legs (nobody does).
        $this->assertSame(['chain'], $lines['smartapi']['facts']);
        $this->assertSame([], $lines['kotak']['facts']);
    }

    public function test_an_option_chain_package_whose_session_has_no_provider_owns_nothing(): void
    {
        config()->set('marketdata.capture.session_providers', ['nse' => 'kotak']);
        $policyId = $this->chainPolicy('nse_stk');

        $lines = $this->resolve([
            ['policy_id' => $policyId, 'product_id' => $this->futProduct, 'fact_type' => 'option_chain', 'precedence' => ['kotak', 'smartapi']],
        ]);

        $this->assertSame([], $lines['kotak']['facts']);
        $this->assertSame([], $lines['smartapi']['facts']);
    }

    /** A continuous series is rolled from dated contracts; "no provider" would read as a fault. */
    public function test_a_continuous_package_is_reported_as_derived_not_as_missing_a_provider(): void
    {
        DB::table('products')->insert([
            'id' => 9, 'exchange_id' => 1, 'underlying_id' => 1, 'exchange_segment_id' => 1,
            'code' => 'RELIANCE_CONT', 'name' => 'Reliance Continuous', 'kind' => 'continuous_future',
            'quote_currency' => 'INR', 'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $owners = app(Resolver::class)->describe([
            'RELIANCE|NSE' => [
                'symbol' => 'RELIANCE', 'venue' => 'NSE',
                'packages' => [
                    ['policy_id' => 77, 'product_id' => 9, 'fact_type' => 'bars', 'precedence' => ['smartapi']],
                ],
            ],
        ])['owners'];

        $this->assertSame(Resolver::OWNER_DERIVED, $owners[77]);
    }

    private function chainPolicy(string $session): int
    {
        return DB::table('collection_policies')->insertGetId([
            'scope_type' => 'product', 'scope_id' => $this->futProduct, 'fact_type' => 'option_chain',
            'granularity' => null, 'selector' => json_encode(['capture' => ['name' => 'RELIANCE', 'session' => $session]]),
            'cadence_seconds' => 60, 'provider_precedence' => json_encode(['kotak', 'smartapi']),
            'is_prospective_only' => true, 'is_active' => true, 'live_enabled' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** Futures legs are not cash — three Silver contracts must not invent a cash id. */
    public function test_a_futures_only_package_has_no_cash_id(): void
    {
        $lines = $this->resolve([
            ['product_id' => $this->futProduct, 'fact_type' => 'bars', 'precedence' => ['smartapi']],
        ]);

        $this->assertSame(Resolver::ROLE_PRIMARY, $lines['smartapi']['role']);
        $this->assertSame(2, $lines['smartapi']['mapped'], 'two futures legs are still mapped for collection');
        $this->assertNull($lines['smartapi']['token'], 'futures tokens must not appear as the cash id');
        $this->assertFalse($lines['smartapi']['has_cash']);
    }

    public function test_one_provider_can_own_different_facts_across_packages(): void
    {
        $this->map($this->instrument($this->cashProduct, 'RELIANCE-K'), 'kotak', 'K-2885');

        $lines = $this->resolve([
            // Kotak leads both, but cannot serve bars — so the two facts land on two providers.
            ['product_id' => $this->cashProduct, 'fact_type' => 'bars', 'precedence' => ['kotak', 'smartapi']],
            ['product_id' => $this->cashProduct, 'fact_type' => 'quotes', 'precedence' => ['kotak', 'smartapi']],
        ]);

        $this->assertSame(['bars'], $lines['smartapi']['facts']);
        $this->assertSame(['quotes'], $lines['kotak']['facts']);
    }

    /** Catalogue ids show even when the provider is not yet wired for collection. */
    public function test_unmapped_providers_still_show_their_catalogue_instrument_id(): void
    {
        DB::table('instrument_master')->insert([
            [
                'source' => 'kotak', 'exchange' => 'nse_cm', 'instrument_token' => '2885',
                'symbol' => 'RELIANCE-EQ', 'name' => 'RELIANCE', 'instrument_type' => '',
                'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'source' => 'fyers', 'exchange' => 'NSE', 'instrument_token' => '10100000002885',
                'symbol' => 'NSE:RELIANCE-EQ', 'name' => 'RELIANCE', 'instrument_type' => 'EQ',
                'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'source' => 'kotak', 'exchange' => 'nse_cm', 'instrument_token' => '12713',
                'symbol' => 'RELIANCE-BL', 'name' => 'RELIANCE', 'instrument_type' => '',
                'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
            ],
        ]);

        $lines = $this->resolve([
            ['product_id' => $this->cashProduct, 'fact_type' => 'bars', 'precedence' => ['smartapi']],
        ]);

        $this->assertSame(Resolver::ROLE_PRIMARY, $lines['smartapi']['role']);
        $this->assertSame('2885', $lines['smartapi']['token']);

        $this->assertSame(Resolver::ROLE_UNMAPPED, $lines['kotak']['role']);
        $this->assertSame('2885', $lines['kotak']['token'], 'Kotak cash id from instrument_master, not the BL scrip');

        $this->assertSame(Resolver::ROLE_UNMAPPED, $lines['fyers']['role']);
        $this->assertSame('10100000002885', $lines['fyers']['token']);
    }

    /**
     * @param  list<array{product_id: int, fact_type: string, precedence: list<string>}>  $packages
     * @return array<string, array{provider: string, label: string, token: ?string, mapped: int, role: string, facts: list<string>, note: string}>
     */
    private function resolve(array $packages): array
    {
        $resolved = app(Resolver::class)->resolve([
            'RELIANCE|NSE' => [
                'symbol' => 'RELIANCE',
                'venue' => 'NSE',
                'packages' => $packages,
            ],
        ]);

        return collect($resolved['RELIANCE|NSE'])->keyBy('provider')->all();
    }

    private function instrument(int $productId, string $symbol): int
    {
        $kind = $productId === $this->futProduct ? 'future' : 'equity';

        return DB::table('instruments')->insertGetId([
            'underlying_id' => 1, 'product_id' => $productId, 'exchange_segment_id' => 1,
            'kind' => $kind, 'symbol' => $symbol, 'canonical_key' => 'NSE:'.$symbol,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function map(int $instrumentId, string $provider, string $token): void
    {
        DB::table('provider_instrument_map')->insert([
            'instrument_id' => $instrumentId, 'provider' => $provider, 'provider_token' => $token,
            'is_active' => true, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return array<string, mixed> */
    private function capability(string $provider, string $fact, bool $supported, ?string $notes = null): array
    {
        return [
            'provider' => $provider, 'venue_code' => '*', 'fact_type' => $fact,
            'is_supported' => $supported, 'is_verified' => true, 'notes' => $notes,
            'max_history_days' => null, 'created_at' => now(), 'updated_at' => now(),
        ];
    }
}
