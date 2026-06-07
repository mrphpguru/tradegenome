<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\Models\InstrumentMaster;
use App\Domain\MarketData\Services\ScripMasterImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScripMasterImporterTest extends TestCase
{
    use RefreshDatabase;

    private function rows(): array
    {
        return [
            ['token' => '2885', 'symbol' => 'RELIANCE-EQ', 'name' => 'RELIANCE', 'expiry' => '',
                'strike' => '-1.000000', 'lotsize' => '1', 'instrumenttype' => '', 'exch_seg' => 'NSE', 'tick_size' => '5.000000'],
            ['token' => '43215', 'symbol' => 'NIFTY29MAY2523500CE', 'name' => 'NIFTY', 'expiry' => '29MAY2025',
                'strike' => '2350000.000000', 'lotsize' => '75', 'instrumenttype' => 'OPTIDX', 'exch_seg' => 'NFO', 'tick_size' => '5.000000'],
            ['token' => '43216', 'symbol' => 'NIFTY29MAY2523500PE', 'name' => 'NIFTY', 'expiry' => '29MAY2025',
                'strike' => '2350000.000000', 'lotsize' => '75', 'instrumenttype' => 'OPTIDX', 'exch_seg' => 'NFO', 'tick_size' => '5.000000'],
            ['token' => '256265', 'symbol' => 'CRUDEOIL19JUN25FUT', 'name' => 'CRUDEOIL', 'expiry' => '19JUN2025',
                'strike' => '-1.000000', 'lotsize' => '100', 'instrumenttype' => 'FUTCOM', 'exch_seg' => 'MCX', 'tick_size' => '1.000000'],
            // Out of scope — currency segment, must be filtered out.
            ['token' => '99999', 'symbol' => 'USDINR', 'name' => 'USDINR', 'expiry' => '',
                'strike' => '-1', 'lotsize' => '1', 'instrumenttype' => 'UNDCUR', 'exch_seg' => 'CDS', 'tick_size' => '0.25'],
        ];
    }

    public function test_filters_segments_and_maps_fields(): void
    {
        $count = (new ScripMasterImporter())->import($this->rows());

        $this->assertSame(4, $count); // CDS row excluded
        $this->assertDatabaseCount('instrument_master', 4);
        $this->assertDatabaseMissing('instrument_master', ['symbol' => 'USDINR']);

        $option = InstrumentMaster::where('symbol', 'NIFTY29MAY2523500CE')->firstOrFail();
        $this->assertSame('NFO', $option->exchange);
        $this->assertSame('NIFTY', $option->name);
        $this->assertSame('CE', $option->option_type);
        $this->assertSame('23500.0000', $option->strike_price);      // ×100 de-scaled
        $this->assertSame('2025-05-29', $option->expiry_date->toDateString());
        $this->assertSame(75, $option->lot_size);

        $equity = InstrumentMaster::where('symbol', 'RELIANCE-EQ')->firstOrFail();
        $this->assertNull($equity->strike_price);
        $this->assertNull($equity->expiry_date);
        $this->assertNull($equity->option_type);
    }

    public function test_reimport_is_idempotent(): void
    {
        $importer = new ScripMasterImporter();
        $importer->import($this->rows());
        $importer->import($this->rows()); // again

        $this->assertDatabaseCount('instrument_master', 4); // upsert, no duplicates
    }
}
