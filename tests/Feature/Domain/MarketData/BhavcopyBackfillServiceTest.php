<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Bhavcopy\BhavcopyDownloader;
use App\Domain\MarketData\Bhavcopy\BhavcopySource;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Services\BhavcopyBackfillService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BhavcopyBackfillServiceTest extends TestCase
{
    use RefreshDatabase;

    private function fakeDownloader(string $csv): BhavcopyDownloader
    {
        return new class($csv) implements BhavcopyDownloader
        {
            public function __construct(private string $csv) {}

            public function csv(BhavcopySource $source, CarbonImmutable $date): ?string
            {
                return $source->segment() === 'nse_fo' ? $this->csv : null;
            }
        };
    }

    public function test_writes_one_bhavcopy_capture_per_day_at_nearest_expiry(): void
    {
        $csv = implode("\n", [
            'TradDt,Sgmt,FinInstrmTp,TckrSymb,XpryDt,StrkPric,OptnTp,ClsPric,OpnIntrst,TtlTradgVol',
            '2026-06-08,FO,IDF,NIFTY,2026-06-25,0,,23250.5,1500000,200000',
            '2026-06-08,FO,IDO,NIFTY,2026-06-25,23200,CE,210,1000000,40000',
            '2026-06-08,FO,IDO,NIFTY,2026-06-25,23200,PE,140,900000,30000',
            '2026-06-08,FO,IDO,NIFTY,2026-06-25,23250,CE,180,1200000,50000',
            '2026-06-08,FO,IDO,NIFTY,2026-06-25,23250,PE,150,1100000,45000',
            '2026-06-08,FO,IDO,NIFTY,2026-07-30,23250,CE,260,90000,3000', // far expiry — excluded
        ]);

        $service = new BhavcopyBackfillService($this->fakeDownloader($csv));
        $monday = CarbonImmutable::parse('2026-06-01')->next(\Carbon\CarbonInterface::MONDAY); // weekday < expiry

        $results = $service->backfill($monday, $monday, ['NIFTY']);

        $this->assertSame('ok', $results[0]['status']);
        $this->assertSame(2, $results[0]['strikes']);

        $capture = OptionChainCapture::with('strikes')->where('source', 'bhavcopy')->firstOrFail();
        $this->assertSame('NIFTY', $capture->underlying);
        $this->assertSame('nse_fo', $capture->exchange);
        $this->assertSame('2026-06-25', $capture->expiry_date->toDateString());
        $this->assertSame('23250.0000', $capture->atm_strike);   // nearest to future 23250.5
        $this->assertSame('23250.5000', $capture->future_ref);
        $this->assertSame(1500000, $capture->future_oi);
        $this->assertSame('15:30', $capture->captured_at->timezone('Asia/Kolkata')->format('H:i'));
        $this->assertCount(2, $capture->strikes);                // only the 2026-06-25 strikes

        $atm = $capture->strikes->firstWhere('strike', '23250.0000');
        $this->assertSame(1200000, $atm->ce_oi);
        $this->assertSame(1100000, $atm->pe_oi);
    }

    public function test_is_idempotent_without_overwrite(): void
    {
        $csv = implode("\n", [
            'TradDt,Sgmt,FinInstrmTp,TckrSymb,XpryDt,StrkPric,OptnTp,ClsPric,OpnIntrst,TtlTradgVol',
            '2026-06-08,FO,IDF,NIFTY,2026-06-25,0,,23250,1500000,200000',
            '2026-06-08,FO,IDO,NIFTY,2026-06-25,23250,CE,180,1200000,50000',
            '2026-06-08,FO,IDO,NIFTY,2026-06-25,23250,PE,150,1100000,45000',
        ]);

        $service = new BhavcopyBackfillService($this->fakeDownloader($csv));
        $monday = CarbonImmutable::parse('2026-06-01')->next(\Carbon\CarbonInterface::MONDAY);

        $service->backfill($monday, $monday, ['NIFTY']);
        $second = $service->backfill($monday, $monday, ['NIFTY']);

        $this->assertSame('exists', $second[0]['status']);
        $this->assertSame(1, OptionChainCapture::where('source', 'bhavcopy')->count());
    }
}
