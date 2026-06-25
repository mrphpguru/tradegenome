<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Providers\KotakChainCaptureProvider;
use App\Domain\MarketData\Providers\SmartApiChainCaptureProvider;
use App\Domain\MarketData\Services\ChainCaptureProviderRegistry;
use Tests\TestCase;

class ChainCaptureProviderRegistryTest extends TestCase
{
    private function registry(): ChainCaptureProviderRegistry
    {
        return app(ChainCaptureProviderRegistry::class);
    }

    private function sources(array $ordered): array
    {
        return array_map(fn ($p) => $p->source(), $ordered);
    }

    public function test_orders_providers_by_config_priority(): void
    {
        config(['brokerfeed.providers' => ['kotakneo', 'smartapi']]);

        $ordered = $this->registry()->ordered();

        $this->assertInstanceOf(KotakChainCaptureProvider::class, $ordered[0]);
        $this->assertInstanceOf(SmartApiChainCaptureProvider::class, $ordered[1]);
        $this->assertSame(['kotak', 'smartapi'], $this->sources($ordered));
    }

    public function test_smartapi_can_be_primary(): void
    {
        config(['brokerfeed.providers' => ['smartapi', 'kotakneo']]);

        $this->assertSame(['smartapi', 'kotak'], $this->sources($this->registry()->ordered()));
    }

    public function test_unknown_or_empty_config_falls_back_to_kotak(): void
    {
        config(['brokerfeed.providers' => ['dhan']]);   // not yet implemented
        $this->assertSame(['kotak'], $this->sources($this->registry()->ordered()));

        config(['brokerfeed.providers' => []]);
        $this->assertSame(['kotak'], $this->sources($this->registry()->ordered()));
    }
}
