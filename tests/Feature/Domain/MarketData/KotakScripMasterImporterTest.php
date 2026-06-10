<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Services\KotakScripMasterImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class KotakScripMasterImporterTest extends TestCase
{
    use RefreshDatabase;

    /** Rows taken verbatim from live Kotak scrip-master CSVs (header-normalized). */
    private function rows(): array
    {
        return [
            // nse_fo option (BANKNIFTY 65400 PE, 30 Jun 2026)
            [
                'pSymbol' => '35001', 'pExchSeg' => 'nse_fo', 'pInstType' => 'OPTIDX',
                'pSymbolName' => 'BANKNIFTY', 'pTrdSymbol' => 'BANKNIFTY26JUN65400PE',
                'pOptionType' => 'PE', 'pScripRefKey' => 'BANKNIFTY30JUN2665400.00PE',
                'lLotSize' => '30', 'lExpiryDate' => '1467297000', 'dStrikePrice' => '6.54e+06', 'dTickSize' => '5',
            ],
            // nse_cm index (NIFTY) — no expiry/strike/option
            [
                'pSymbol' => '26000', 'pExchSeg' => 'nse_cm', 'pInstType' => '',
                'pSymbolName' => 'NIFTY', 'pTrdSymbol' => 'NIFTY', 'pOptionType' => '',
                'pScripRefKey' => 'NIFTY', 'lLotSize' => '1', 'lExpiryDate' => '-1',
                'dStrikePrice' => '-1', 'dTickSize' => '-1',
            ],
        ];
    }

    public function test_maps_kotak_columns_with_kotak_source_and_tokens(): void
    {
        $count = (new KotakScripMasterImporter())->import($this->rows());

        $this->assertSame(2, $count);
        $this->assertDatabaseCount('instrument_master', 2);

        $option = InstrumentMaster::where('instrument_token', '35001')->firstOrFail();
        $this->assertSame('kotak', $option->source);
        $this->assertSame('nse_fo', $option->exchange);            // Kotak segment, kept raw for Quotes API
        $this->assertSame('BANKNIFTY26JUN65400PE', $option->symbol);
        $this->assertSame('BANKNIFTY', $option->name);
        $this->assertSame('PE', $option->option_type);
        $this->assertSame('65400.0000', $option->strike_price);    // 6.54e+06 ÷ 100
        $this->assertSame('2026-06-30', $option->expiry_date->toDateString()); // from pScripRefKey 30JUN26
        $this->assertSame(30, $option->lot_size);

        $index = InstrumentMaster::where('instrument_token', '26000')->firstOrFail();
        $this->assertSame('nse_cm', $index->exchange);
        $this->assertNull($index->expiry_date);
        $this->assertNull($index->strike_price);
        $this->assertNull($index->option_type);
        $this->assertSame(1, $index->lot_size);
    }

    public function test_mcx_expiry_uses_unix_epoch_not_the_nest_offset(): void
    {
        // MCX leaves pScripRefKey empty and stores a 1970 Unix epoch (23:59:59 UTC
        // on expiry day); 1782431999 = 2026-06-25, matching the symbol's 25JUN26.
        (new KotakScripMasterImporter())->import([[
            'pSymbol' => '504265', 'pExchSeg' => 'mcx_fo', 'pInstType' => 'FUTCOM',
            'pSymbolName' => 'NATURALGAS', 'pTrdSymbol' => 'NATURALGAS25JUN26FUT',
            'pOptionType' => 'XX', 'pScripRefKey' => '', 'lLotSize' => '1250',
            'lExpiryDate' => '1782431999', 'dStrikePrice' => '0', 'dTickSize' => '10',
        ]]);

        $fut = InstrumentMaster::where('instrument_token', '504265')->firstOrFail();
        $this->assertSame('2026-06-25', $fut->expiry_date->toDateString());
    }

    public function test_reimport_is_idempotent_and_coexists_with_other_sources(): void
    {
        InstrumentMaster::create([
            'source' => 'smartapi', 'exchange' => 'NFO', 'instrument_token' => '35001',
            'symbol' => 'BANKNIFTY...', 'name' => 'BANKNIFTY',
        ]);

        $importer = new KotakScripMasterImporter();
        $importer->import($this->rows());
        $importer->import($this->rows());

        // Kotak rows upsert in place; the same token under a different source is untouched.
        $this->assertDatabaseCount('instrument_master', 3); // 1 smartapi + 2 kotak
        $this->assertSame(2, InstrumentMaster::where('source', 'kotak')->count());
    }
}
