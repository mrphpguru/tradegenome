<?php

namespace Tests\Unit\Domain\BrokerImport;

use App\Domain\BrokerImport\Exceptions\ContractNoteParseException;
use App\Domain\BrokerImport\Parsers\KotakNeoContractNoteParser;
use App\Domain\Execution\Enums\LegSide;
use PHPUnit\Framework\TestCase;

/**
 * Canned `pdftotext -raw` text mirroring real Kotak notes (NSE F&O +
 * MCX commodity, wrapped contract descriptions, brought-forward rows).
 */
class KotakNeoContractNoteParserTest extends TestCase
{
    private KotakNeoContractNoteParser $parser;

    protected function setUp(): void
    {
        $this->parser = new KotakNeoContractNoteParser();
    }

    private function rawNote(): string
    {
        return implode("\n", [
            'CONTRACT NOTE',
            'Contract Note No. : 5324417 Trade Date 21/05/2026',
            'Derivative Segment Summary',
            'OPTIDX NIFTY 26/MAY/26 23600 CE B 130 182.1750 0.1538 182.3288 23702.75',
            'OPTIDX NIFTY 26/MAY/26 23600 CE S -130 187.6000 0.1538 187.4462 -24368.00',
            'OPTIDX NIFTY 26/MAY/26 22000 PE BF/ 65',
            'OPTFUT NATURALGAS 22/MAY/26 300 CE-MCX B 1 0.8500 0.0080 0.8580 1072.50',
            'Cl. Corp. NCL Cl. Segment : FO Cl. Book Type : FUTURES Settlement Date : 22/05/2026 Product : DEFAULT',
            'NSEF 1300000151966395 13:24:232078905 13:24:23',
            'OPTIDX NIFTY 26/MAY/26 23600',
            'CE',
            'B 65 175.4500 0.1538 175.6038 11,414.25',
            'NSEF 1300000188494135 14:31:102637213 14:31:10',
            'OPTIDX NIFTY 26/MAY/26 23600',
            'CE',
            'S 65 192.9000 0.1538 192.7462 -12,528.50',
            'Buy Average 65 175.4500 11,414.25',
            'Sell Average 65 192.7462 12,528.50',
            'Cl. Corp. MCXCCL Cl. Segment : FO Cl. Book Type : FUTURES Settlement Date : 22/05/2026 Product : DEFAULT',
            'MCX 614133332791320 23:05:28331963963 23:05:28',
            'OPTFUT NATURALGAS',
            '22/MAY/26 300 CE',
            'B 1 0.8500 0.0080 0.8580 1,072.50',
            'B/F',
            'OPTIDX NIFTY 26/MAY/26 22000',
            'PE',
            'B 65 0.00',
            'Net Payin and Payout Summary',
        ]);
    }

    public function test_parses_each_fill_with_exchange_side_and_price(): void
    {
        $fills = $this->parser->parse($this->rawNote())->fills;

        // 2 NSE 23600 CE fills + 1 MCX NATURALGAS fill; the B/F NIFTY row is skipped.
        $this->assertCount(3, $fills);

        $this->assertSame('OPTIDX NIFTY 26/MAY/26 23600 CE', $fills[0]->instrument);
        $this->assertSame('NSE', $fills[0]->exchange);
        $this->assertSame(LegSide::Buy, $fills[0]->side);
        $this->assertSame(65, $fills[0]->quantity);
        $this->assertSame('175.4500', $fills[0]->price);
        $this->assertSame('2078905', $fills[0]->tradeNo);

        $this->assertSame(LegSide::Sell, $fills[1]->side);
        $this->assertSame('192.9000', $fills[1]->price);
    }

    public function test_combines_trade_date_with_fill_time(): void
    {
        $fills = $this->parser->parse($this->rawNote())->fills;

        $this->assertSame('2026-05-21 13:24:23', $fills[0]->tradeTime->format('Y-m-d H:i:s'));
        $this->assertSame('Asia/Kolkata', $fills[0]->tradeTime->getTimezone()->getName());
    }

    public function test_reconstructs_mcx_fill_with_wrapped_contract_and_night_time(): void
    {
        $fills = $this->parser->parse($this->rawNote())->fills;
        $mcx = $fills[2];

        $this->assertSame('MCX', $mcx->exchange);
        $this->assertSame('OPTFUT NATURALGAS 22/MAY/26 300 CE', $mcx->instrument);
        $this->assertSame('0.8500', $mcx->price);
        $this->assertSame('23:05:28', $mcx->tradeTime->format('H:i:s'));
    }

    public function test_skips_brought_forward_rows(): void
    {
        $fills = $this->parser->parse($this->rawNote())->fills;

        foreach ($fills as $f) {
            $this->assertStringNotContainsString('22000', $f->instrument);
        }
    }

    public function test_parses_summary_lines_for_cross_check(): void
    {
        $summary = $this->parser->parse($this->rawNote())->summary;

        // 2 traded (23600 CE buy/sell) + 1 brought-forward (22000 PE) + 1 MCX buy.
        $this->assertCount(4, $summary);

        $traded = array_values(array_filter($summary, fn ($s) => ! $s->broughtForward));
        $this->assertCount(3, $traded);

        $this->assertSame('OPTIDX NIFTY 26/MAY/26 23600 CE', $traded[0]->instrument);
        $this->assertSame(LegSide::Buy, $traded[0]->side);
        $this->assertSame(130, $traded[0]->quantity);
        $this->assertSame('182.1750', $traded[0]->wap);

        // -MCX suffix stripped to match the detailed instrument.
        $this->assertSame('OPTFUT NATURALGAS 22/MAY/26 300 CE', $traded[2]->instrument);
        $this->assertSame('MCX', $traded[2]->exchange);
    }

    public function test_throws_when_detailed_table_is_absent(): void
    {
        $this->expectException(ContractNoteParseException::class);

        $this->parser->parse("CONTRACT NOTE\nTrade Date 21/05/2026\nThank you for trading.");
    }
}
