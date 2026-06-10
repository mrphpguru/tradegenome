<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Bhavcopy\McxBhavcopy;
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
}
