<?php

namespace Tests\Feature\Domain\Dataset;

use App\Domain\Dataset\Services\FuturesContractResolver;
use App\Domain\MarketData\Models\InstrumentMaster;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FuturesContractResolverTest extends TestCase
{
    use RefreshDatabase;

    private function instrument(string $symbol, string $type, ?string $expiry, int $token): void
    {
        InstrumentMaster::create([
            'source' => 'smartapi', 'exchange' => 'MCX', 'instrument_token' => (string) $token,
            'symbol' => $symbol, 'name' => 'CRUDEOIL', 'instrument_type' => $type,
            'expiry_date' => $expiry, 'is_active' => true,
        ]);
    }

    public function test_candidates_are_non_expired_futures_ordered_nearest_first(): void
    {
        $this->instrument('CRUDEOIL19AUG26FUT', 'FUTCOM', '2026-08-19', 1);
        $this->instrument('CRUDEOIL20JUL26FUT', 'FUTCOM', '2026-07-20', 2);
        $this->instrument('CRUDEOIL18MAY26FUT', 'FUTCOM', '2026-05-18', 3); // expired (before asOf)
        $this->instrument('CRUDEOILCOM', 'COMDTY', null, 4);                 // continuous — not a contract

        $resolver = app(FuturesContractResolver::class);
        $asOf = CarbonImmutable::parse('2026-06-13');

        $candidates = $resolver->candidates('CRUDEOIL', 'MCX', $asOf);

        // Expired + COMDTY excluded; the two live contracts in nearest-first order.
        $this->assertSame(
            ['CRUDEOIL20JUL26FUT', 'CRUDEOIL19AUG26FUT'],
            $candidates->pluck('symbol')->all(),
        );
        $this->assertSame('CRUDEOIL20JUL26FUT', $resolver->frontMonth('CRUDEOIL', 'MCX', $asOf)->symbol);
    }
}
