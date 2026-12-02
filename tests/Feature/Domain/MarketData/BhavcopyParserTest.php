<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Bhavcopy\McxBhavcopy;
use App\Domain\MarketData\Bhavcopy\NseLegacyFoBhavcopy;
use App\Domain\MarketData\Bhavcopy\UdiffFoBhavcopy;
use Tests\TestCase;

class BhavcopyParserTest extends TestCase
{
    public function test_udiff_parses_index_options_and_future(): void
    {
        $csv = implode("\n", [
            'TradDt,Sgmt,FinInstrmTp,TckrSymb,XpryDt,StrkPric,OptnTp,ClsPric,OpnIntrst,TtlTradgVol',
            '2026-06-10,FO,IDF,NIFTY,2026-06-25,0,,23250.5,1500000,200000',
            '2026-06-10,FO,IDO,NIFTY,2026-06-25,23250,CE,180.5,1200000,50000',
            '2026-06-10,FO,IDO,NIFTY,2026-06-25,23250,PE,150.0,1100000,40000',
            '2026-06-10,FO,IDO,NIFTY,2026-07-30,23250,CE,260.0,90000,3000',
            '2026-06-10,FO,IDO,BANKNIFTY,2026-06-25,55000,CE,400.0,80000,7000',
        ]);

        $rows = (new UdiffFoBhavcopy('nse_fo', 'https://x/{Ymd}.zip', '15:30'))->parse($csv);

        $this->assertCount(5, $rows);

        $future = collect($rows)->first(fn ($r) => $r->underlying === 'NIFTY' && ! $r->isOption());
        $this->assertSame('future', $future->kind);
        $this->assertNull($future->optionType);
        $this->assertSame(23250.5, $future->close);
        $this->assertSame(1500000, $future->oi);

        $ceFut = collect($rows)->first(fn ($r) => $r->underlying === 'NIFTY' && $r->optionType === 'CE' && $r->expiry === '2026-06-25');
        $this->assertSame(23250.0, $ceFut->strike);
        $this->assertSame(1200000, $ceFut->oi);
        $this->assertSame(50000, $ceFut->volume);
    }

    public function test_mcx_parses_with_aliased_headers(): void
    {
        $csv = implode("\n", [
            'Date,InstrumentName,Symbol,ExpiryDate,StrikePrice,OptionType,ClosePrice,OpenInterest,Volume',
            '10-Jun-2026,FUTCOM,NATURALGAS,25-Jun-2026,0,,305.4,17732,3800',
            '10-Jun-2026,OPTFUT,NATURALGAS,25-Jun-2026,305,CE,8.5,12500,400',
            '10-Jun-2026,OPTFUT,NATURALGAS,25-Jun-2026,305,PE,7.2,15000,520',
        ]);

        $rows = (new McxBhavcopy('https://mcx/{Ymd}', '23:30'))->parse($csv);

        $this->assertCount(3, $rows);

        $fut = collect($rows)->first(fn ($r) => ! $r->isOption());
        $this->assertSame('2026-06-25', $fut->expiry);
        $this->assertSame(17732, $fut->oi);

        $pe = collect($rows)->first(fn ($r) => $r->optionType === 'PE');
        $this->assertSame(305.0, $pe->strike);
        $this->assertSame(15000, $pe->oi);
    }

    public function test_nse_legacy_parses_options_and_futures_with_contracts_and_units_oi(): void
    {
        // the real column layout of fo{DD}{MON}{YYYY}bhav.csv (trailing comma included)
        $csv = implode("\n", [
            'INSTRUMENT,SYMBOL,EXPIRY_DT,STRIKE_PR,OPTION_TYP,OPEN,HIGH,LOW,CLOSE,SETTLE_PR,CONTRACTS,VAL_INLAKH,OPEN_INT,CHG_IN_OI,TIMESTAMP,',
            'FUTIDX,NIFTY,28-Oct-2021,0,XX,18100,18200,18050,18150.4,18150.4,250000,2268750,11200000,5000,07-OCT-2021,',
            'OPTIDX,NIFTY,07-Oct-2021,17800,CE,120,150,90,101.35,101.35,410000,3700000,2500000,-1000,07-OCT-2021,',
            'OPTIDX,NIFTY,07-Oct-2021,17800,PE,60,80,40,55.1,55.1,380000,3300000,3100000,2000,07-OCT-2021,',
            'OPTSTK,RELIANCE,28-Oct-2021,2600,CE,30,35,28,31,31,1000,900,50000,0,07-OCT-2021,',
            'FUTSTK,RELIANCE,28-Oct-2021,0,XX,2610,2620,2600,2615,2615,500,400,90000,0,07-OCT-2021,',
        ]);
        $rows = (new NseLegacyFoBhavcopy('https://x/{Y}/{MON}/fo{d}{MON}{Y}bhav.csv.zip', '15:30'))->parse($csv);

        $this->assertCount(5, $rows);
        $fut = collect($rows)->first(fn ($r) => $r->underlying === 'NIFTY' && ! $r->isOption());
        $this->assertSame(['future', '2021-10-28', null, null, 18150.4, 11200000, 250000],
            [$fut->kind, $fut->expiry, $fut->strike, $fut->optionType, $fut->close, $fut->oi, $fut->volume]);
        $ce = collect($rows)->first(fn ($r) => $r->underlying === 'NIFTY' && $r->optionType === 'CE');
        $this->assertSame(['option', '2021-10-07', 17800.0, 101.35, 2500000, 410000],
            [$ce->kind, $ce->expiry, $ce->strike, $ce->close, $ce->oi, $ce->volume]);
    }

    public function test_nse_legacy_url_and_a_non_legacy_file_parse_to_nothing(): void
    {
        $src = new NseLegacyFoBhavcopy('https://h/DERIVATIVES/{Y}/{MON}/fo{d}{MON}{Y}bhav.csv.zip', '15:30');
        $this->assertSame('https://h/DERIVATIVES/2021/DEC/fo01DEC2021bhav.csv.zip', $src->url(\Carbon\CarbonImmutable::parse('2021-12-01')));
        $this->assertSame('nse_fo', $src->segment());
        $this->assertSame([], $src->parse("TradDt,TckrSymb,XpryDt\n2026-06-10,NIFTY,2026-06-25"));
    }
}
