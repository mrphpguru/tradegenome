<?php

namespace Tests\Feature\Domain\MarketData\Provider;

use App\Domain\MarketData\Provider\Limits\LimitDimension;
use App\Domain\MarketData\Provider\Limits\LimitSource;
use App\Domain\MarketData\Provider\Limits\LimitValue;
use App\Domain\MarketData\Provider\Limits\ProviderLimitRegistry;
use Tests\TestCase;

/**
 * Step 2 — provider capacity is declared data, sourced, and honest about the gaps.
 *
 * The model is judged on two things: that it can express a credit-metered global vendor and a
 * request-metered broker with the same dimensions, and that it never lets an unverified number
 * pass as a fact.
 */
class ProviderLimitModelTest extends TestCase
{
    private function registry(array $config = []): ProviderLimitRegistry
    {
        return new ProviderLimitRegistry($config !== [] ? $config : (array) config('provider_limits.providers'));
    }

    /** An undeclared dimension must read UNKNOWN — never a plausible-looking default. */
    public function test_an_undeclared_dimension_is_unknown_not_a_default(): void
    {
        $limit = $this->registry()->for('fyers')->limit(LimitDimension::MaxConcurrentRequests);   // declared Unknown

        $this->assertFalse($limit->isKnown());
        $this->assertNull($limit->value);
        $this->assertSame(LimitSource::Unknown, $limit->source);
    }

    /** A source nobody has described must not appear to have capacity. */
    public function test_an_unregistered_provider_is_unknown_on_every_dimension(): void
    {
        $limits = $this->registry()->for('polygon');

        foreach (LimitDimension::cases() as $dimension) {
            $this->assertFalse($limits->limit($dimension)->isKnown(),
                "an unregistered provider must not declare {$dimension->value}");
        }
    }

    /** Unknown is not zero and not unlimited — the caller must supply its own fallback. */
    public function test_unknown_forces_the_caller_to_choose_a_fallback(): void
    {
        $unknown = LimitValue::unknown();

        $this->assertSame(99.0, $unknown->valueOr(99.0));
        $this->assertFalse($unknown->isKnown());
    }

    /** Provenance is preserved, and only vendor/observed figures are trustworthy to spend against. */
    public function test_provenance_distinguishes_measured_from_merely_recorded(): void
    {
        $smartapi = $this->registry()->for('smartapi');

        $paced = $smartapi->limit(LimitDimension::MinRequestIntervalMs);
        $this->assertSame(LimitSource::Observed, $paced->source);
        $this->assertTrue($paced->source->isTrustworthy());

        $rps = $smartapi->limit(LimitDimension::RequestsPerSecond);
        $this->assertSame(LimitSource::InternalDocumented, $rps->source);
        $this->assertFalse($rps->source->isTrustworthy(), 'our own note is not vendor authority');

        $window = $smartapi->limit(LimitDimension::MaxWindowDays);
        $this->assertSame(LimitSource::Assumed, $window->source, 'a guess must declare itself a guess');
    }

    /**
     * THE GLOBAL TEST: Twelve Data meters CREDITS, not requests. It must fit the same dimensions
     * with no vendor-specific structure anywhere.
     */
    public function test_a_credit_metered_vendor_fits_the_same_model(): void
    {
        $td = $this->registry()->for('twelvedata');

        $this->assertSame('market_data_vendor', $td->type);
        $this->assertSame(800.0, $td->limit(LimitDimension::CreditsPerDay)->value);
        $this->assertSame(8.0, $td->limit(LimitDimension::CreditsPerMinute)->value);
        $this->assertSame(1.0, $td->limit(LimitDimension::CreditsPerRequest)->value);
        $this->assertSame(5000.0, $td->limit(LimitDimension::MaxBarsPerRequest)->value);

        // And it honestly declines to guess the dimensions nobody has established.
        $this->assertFalse($td->limit(LimitDimension::RequestsPerSecond)->isKnown());
        $this->assertFalse($td->limit(LimitDimension::MaxLookbackDays)->isKnown());
    }

    /** A broker metered in requests and a vendor metered in credits share one vocabulary. */
    public function test_request_metered_and_credit_metered_sources_coexist(): void
    {
        $registry = $this->registry();

        $this->assertTrue($registry->for('smartapi')->limit(LimitDimension::MinRequestIntervalMs)->isKnown());
        $this->assertFalse($registry->for('smartapi')->limit(LimitDimension::CreditsPerDay)->isKnown());

        $this->assertTrue($registry->for('twelvedata')->limit(LimitDimension::CreditsPerDay)->isKnown());
        $this->assertFalse($registry->for('twelvedata')->limit(LimitDimension::MinRequestIntervalMs)->isKnown());
    }

    /** Providers do not constrain every endpoint alike, so a capability may narrow a dimension. */
    public function test_a_capability_override_narrows_the_provider_default(): void
    {
        $registry = $this->registry([
            'acme' => [
                'type' => 'market_data_vendor',
                'limits' => ['max_window_days' => ['value' => 90, 'source' => 'vendor_documented']],
                'capabilities' => [
                    'bars' => ['max_window_days' => ['value' => 7, 'source' => 'vendor_documented']],
                ],
            ],
        ]);

        $acme = $registry->for('acme');
        $this->assertSame(90.0, $acme->limit(LimitDimension::MaxWindowDays)->value);
        $this->assertSame(7.0, $acme->limit(LimitDimension::MaxWindowDays, 'bars')->value);
        $this->assertSame(90.0, $acme->limit(LimitDimension::MaxWindowDays, 'quotes')->value,
            'a capability that declares nothing inherits the provider default');
    }

    /** Malformed config must degrade to UNKNOWN rather than coerce to a number. */
    public function test_a_malformed_declaration_becomes_unknown_rather_than_a_coerced_number(): void
    {
        $registry = $this->registry([
            'acme' => ['type' => 'x', 'limits' => [
                'requests_per_second' => ['value' => 'lots', 'source' => 'vendor_documented'],
                'not_a_real_dimension' => ['value' => 5, 'source' => 'vendor_documented'],
            ]],
        ]);

        $this->assertFalse($registry->for('acme')->limit(LimitDimension::RequestsPerSecond)->isKnown());
        $this->assertSame([], $registry->for('acme')->knownDimensions());
    }

    /** Operating limitations are declared data too, so routing can act on them later. */
    public function test_every_declared_provider_carries_human_readable_demerits(): void
    {
        foreach (['smartapi', 'fyers', 'kotak', 'twelvedata'] as $provider) {
            $this->assertNotEmpty($this->registry()->for($provider)->demerits,
                "{$provider} must declare its known limitations");
        }
    }

    /**
     * STEP 3 READINESS: a planner must be able to compute capacity for every source without
     * naming one. This walks the registry generically and reports what it could spend against —
     * exactly what routing will do, with no provider identifiers in the logic.
     */
    public function test_capacity_can_be_computed_generically_without_naming_providers(): void
    {
        $registry = $this->registry();
        $plannable = [];

        foreach ($registry->declared() as $provider) {
            $limits = $registry->for($provider);

            foreach (LimitDimension::cases() as $dimension) {
                $limit = $limits->limit($dimension);
                if ($limit->isKnown() && $dimension->isQuota()) {
                    $plannable[$provider][] = $dimension->value;
                }
            }
        }

        // Twelve Data is budgetable today because its credit quota is declared.
        $this->assertArrayHasKey('twelvedata', $plannable);
        $this->assertContains('credits_per_day', $plannable['twelvedata']);

        // SmartAPI is NOT budgetable yet — no quota dimension is established for them. A router
        // must therefore treat them as "capacity unknown", which is the honest answer, not "free".
        $this->assertArrayNotHasKey('smartapi', $plannable);
        // Fyers since 23 Nov 2026: the owner confirmed the Standard plan (5,000 requests a day), so it is budgetable
        $this->assertContains('requests_per_day', $plannable['fyers']);
    }
}
