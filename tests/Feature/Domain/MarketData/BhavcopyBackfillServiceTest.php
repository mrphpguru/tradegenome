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
        config(['marketdata.backfill.all_expiries' => []]);  // not listed: nearest expiry only (auto-roll)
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

    private function chainCsv(): string
    {
        return implode("\n", [
            'TradDt,Sgmt,FinInstrmTp,TckrSymb,XpryDt,StrkPric,OptnTp,ClsPric,OpnIntrst,TtlTradgVol',
            '2026-06-08,FO,IDF,NIFTY,2026-06-25,0,,23250.5,1500000,200000',
            '2026-06-08,FO,IDO,NIFTY,2026-06-11,23250,CE,90,500000,80000',
            '2026-06-08,FO,IDO,NIFTY,2026-06-11,23250,PE,70,450000,70000',
            '2026-06-08,FO,IDO,NIFTY,2026-06-25,23200,CE,210,1000000,40000',
            '2026-06-08,FO,IDO,NIFTY,2026-06-25,23250,PE,150,1100000,45000',
            '2026-06-08,FO,IDO,NIFTY,2026-07-30,23250,CE,260,90000,3000',
            '2026-06-08,FO,IDO,BANKNIFTY,2026-06-11,55000,CE,400,80000,7000',
            '2026-06-08,FO,IDO,BANKNIFTY,2026-06-25,55000,CE,600,60000,5000',
        ]);
    }

    public function test_a_listed_underlying_keeps_every_expiry_and_others_only_the_nearest(): void
    {
        config(['marketdata.backfill.all_expiries' => ['NIFTY']]);
        $service = new BhavcopyBackfillService($this->fakeDownloader($this->chainCsv()));
        $day = CarbonImmutable::parse('2026-06-08');

        $results = $service->backfill($day, $day, ['NIFTY', 'BANKNIFTY']);

        $nifty = OptionChainCapture::where('underlying', 'NIFTY')->orderBy('expiry_date')->get();
        $this->assertSame(['2026-06-11', '2026-06-25', '2026-07-30'], $nifty->map(fn ($c) => $c->expiry_date->toDateString())->all());
        $this->assertSame([1, 2, 1], $nifty->map(fn ($c) => $c->strikes()->count())->all());
        $this->assertTrue($nifty->every(fn ($c) => $c->future_ref === '23250.5000' && $c->source === 'bhavcopy'));
        $bank = OptionChainCapture::where('underlying', 'BANKNIFTY')->get();
        $this->assertSame(['2026-06-11'], $bank->map(fn ($c) => $c->expiry_date->toDateString())->all());
        $this->assertSame(['ok', 'ok', 'ok', 'ok'], collect($results)->pluck('status')->all());
        $this->assertSame(['2026-06-11', '2026-06-25', '2026-07-30', '2026-06-11'], collect($results)->pluck('expiry')->all());

        $again = $service->backfill($day, $day, ['NIFTY']);                // idempotent per expiry
        $this->assertSame(['exists', 'exists', 'exists'], collect($again)->pluck('status')->all());
        $this->assertSame(4, OptionChainCapture::count());
    }

    public function test_a_day_without_a_udiff_file_falls_back_to_the_legacy_format(): void
    {
        config(['marketdata.backfill.all_expiries' => ['NIFTY']]);
        $legacy = implode("\n", [
            'INSTRUMENT,SYMBOL,EXPIRY_DT,STRIKE_PR,OPTION_TYP,OPEN,HIGH,LOW,CLOSE,SETTLE_PR,CONTRACTS,VAL_INLAKH,OPEN_INT,CHG_IN_OI,TIMESTAMP,',
            'FUTIDX,NIFTY,28-Oct-2021,0,XX,1,1,1,18150.4,18150.4,250000,1,11200000,0,07-OCT-2021,',
            'OPTIDX,NIFTY,07-Oct-2021,17800,CE,1,1,1,101.35,101.35,410000,1,2500000,0,07-OCT-2021,',
            'OPTIDX,NIFTY,07-Oct-2021,17800,PE,1,1,1,55.1,55.1,380000,1,3100000,0,07-OCT-2021,',
            'OPTIDX,NIFTY,28-Oct-2021,18000,CE,1,1,1,150,150,90000,1,700000,0,07-OCT-2021,',
        ]);
        $downloader = new class($legacy) implements BhavcopyDownloader
        {
            public array $asked = [];

            public function __construct(private string $legacy) {}

            public function csv(BhavcopySource $source, CarbonImmutable $date): ?string
            {
                $this->asked[] = $source->url($date);

                return str_contains($source->url($date), 'DERIVATIVES') ? $this->legacy : null;   // no UDiFF before 2024
            }
        };
        $day = CarbonImmutable::parse('2021-10-07');

        $results = (new BhavcopyBackfillService($downloader))->backfill($day, $day, ['NIFTY']);

        $this->assertSame(['ok', 'ok'], collect($results)->pluck('status')->all());
        $this->assertStringContainsString('BhavCopy_NSE_FO_0_0_0_20211007', $downloader->asked[0]);
        $this->assertStringContainsString('DERIVATIVES/2021/OCT/fo07OCT2021bhav.csv.zip', $downloader->asked[1]);
        $c = OptionChainCapture::with('strikes')->whereDate('expiry_date', '2021-10-07')->firstOrFail();
        $this->assertSame(['nse_fo', '18150.4000', 1], [$c->exchange, $c->future_ref, $c->strikes->count()]);
        $s = $c->strikes->first();
        $this->assertSame([101.35, 2500000, 410000, 55.1, 3100000, 380000],
            [(float) $s->ce_ltp, (int) $s->ce_oi, (int) $s->ce_volume, (float) $s->pe_ltp, (int) $s->pe_oi, (int) $s->pe_volume]);
    }

    public function test_a_day_that_cannot_be_downloaded_is_reported_and_the_run_goes_on(): void
    {
        config(['marketdata.backfill.all_expiries' => ['NIFTY']]);
        $csv = $this->chainCsv();
        $downloader = new class($csv) implements BhavcopyDownloader
        {
            public function __construct(private string $csv) {}

            public function csv(BhavcopySource $source, CarbonImmutable $date): ?string
            {
                if ($date->toDateString() === '2026-06-08') {
                    throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Resolving timed out');
                }

                return $source->segment() === 'nse_fo' ? str_replace('2026-06-08', '2026-06-09', $this->csv) : null;
            }
        };

        $results = (new BhavcopyBackfillService($downloader))
            ->backfill(CarbonImmutable::parse('2026-06-08'), CarbonImmutable::parse('2026-06-09'), ['NIFTY']);

        $this->assertSame(['download-failed', 'ok', 'ok', 'ok'], collect($results)->pluck('status')->all());
        $this->assertSame('2026-06-08', $results[0]['date']);
        $this->assertSame(3, OptionChainCapture::count());   // the next day was stored
    }

    public function test_the_http_downloader_retries_a_connection_failure(): void
    {
        \Illuminate\Support\Sleep::fake();
        $calls = 0;
        \Illuminate\Support\Facades\Http::fake(function () use (&$calls) {
            if (++$calls < 3) {
                throw new \Illuminate\Http\Client\ConnectionException('cURL error 28: Resolving timed out');
            }

            return \Illuminate\Support\Facades\Http::response('TradDt,TckrSymb\n2026-06-08,NIFTY', 200);
        });
        $src = new \App\Domain\MarketData\Bhavcopy\UdiffFoBhavcopy('bse_fo', 'https://x.test/{Ymd}.csv', '15:30', false);

        $csv = (new \App\Domain\MarketData\Bhavcopy\HttpBhavcopyDownloader)->csv($src, CarbonImmutable::parse('2026-06-08'));

        $this->assertSame(3, $calls);
        $this->assertStringContainsString('NIFTY', (string) $csv);
    }
}
