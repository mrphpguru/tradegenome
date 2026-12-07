<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Services\OptionChainCaptureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * --part=k/n (7 Dec 2026): a slow session split over parallel runs. Angel answered each quote in 2-18 s for hours and
 * one MCX run of four chains passed the minute now and then; two runs of two chains finish inside it. Every
 * underlying must land in exactly one part.
 */
class OptionChainCapturePartsTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<string> */
    private function names(?array $part): array
    {
        config(['marketdata.capture.legacy_config_fallback' => true, 'marketdata.capture.underlyings' => array_map(
            fn ($n) => ['name' => $n, 'opt' => 'mcx_fo', 'fut' => ['mcx_fo', 'FUTCOM'], 'session' => 'mcx'],
            ['NATURALGAS', 'CRUDEOIL', 'GOLD', 'SILVER'],
        ) + [4 => ['name' => 'NIFTY', 'opt' => 'nse_fo', 'fut' => ['nse_fo', 'FUTIDX'], 'session' => 'nse']]]);

        // --only with a broker no provider has: every chain answers "failed" at once, naming its underlying
        $results = app(OptionChainCaptureService::class)->captureAll(true, 'mcx', 'nobroker', true, false, $part);

        return array_column($results, 'underlying');
    }

    public function test_each_part_takes_every_nth_underlying_and_together_they_take_all(): void
    {
        $this->assertSame(['NATURALGAS', 'CRUDEOIL', 'GOLD', 'SILVER'], $this->names(null));
        $this->assertSame(['NATURALGAS', 'GOLD'], $this->names([1, 2]));
        $this->assertSame(['CRUDEOIL', 'SILVER'], $this->names([2, 2]));
    }

    public function test_the_command_reads_part_and_ignores_a_bad_one(): void
    {
        config(['marketdata.capture.enabled' => true]);
        $this->artisan('market:capture-chains', ['--session' => 'nomarket', '--part' => '2/2', '--provider' => 'fyers', '--only' => true])
            ->expectsOutputToContain('No markets open')->assertExitCode(0);
        $this->artisan('market:capture-chains', ['--session' => 'nomarket', '--part' => '3/2', '--provider' => 'fyers', '--only' => true])
            ->expectsOutputToContain('No markets open')->assertExitCode(0);
    }
}
