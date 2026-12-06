<?php

namespace Tests\Unit\Domain\BrokerImport;

use App\Domain\BrokerImport\Parsers\KotakNeoPositionsParser;
use App\Domain\BrokerImport\Symbols\NseOptionSymbolParser;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class KotakNeoPositionsParserTest extends TestCase
{
    private KotakNeoPositionsParser $parser;
    private CarbonImmutable $tradingDate;

    protected function setUp(): void
    {
        $this->parser = new KotakNeoPositionsParser(new NseOptionSymbolParser());
        $this->tradingDate = CarbonImmutable::parse('2026-05-20', 'Asia/Kolkata');
    }

    public function test_parses_real_positions_fixture(): void
    {
        $csv = file_get_contents(dirname(__DIR__, 4).'/tests/Fixtures/BrokerImport/KotakNeoPositions.csv');

        $rows = $this->parser->parse($csv, $this->tradingDate);

        // 8 valid rows (10 lines minus header minus Total row)
        $this->assertCount(8, $rows);

        $first = $rows[0];
        $this->assertSame('NIFTY 23500 CALL 26 MAY NSE', $first->symbolRaw);
        $this->assertSame('NIFTY', $first->underlying);
        $this->assertSame(23500, $first->strike);
        $this->assertSame('CALL', $first->optType);
        $this->assertSame('NSE', $first->exchange);
        $this->assertSame('2026-05-26', $first->expiry->format('Y-m-d'));
        $this->assertSame('NRML', $first->product);
        $this->assertSame(65, $first->buyQty);
        $this->assertSame('202.80', $first->buyAvgPrice);
        $this->assertSame(65, $first->sellQty);
        $this->assertSame('216.60', $first->sellAvgPrice);
        $this->assertSame('897.00', $first->realizedPnl);
        $this->assertSame('CLOSE', $first->status);
        $this->assertFalse($first->unparseable);
    }

    public function test_total_row_is_dropped(): void
    {
        $csv = file_get_contents(dirname(__DIR__, 4).'/tests/Fixtures/BrokerImport/KotakNeoPositions.csv');
        $rows = $this->parser->parse($csv, $this->tradingDate);

        foreach ($rows as $row) {
            $this->assertNotSame('Total', $row->symbolRaw);
        }
    }

    public function test_clustering_groups_all_eight_rows_by_underlying_and_expiry(): void
    {
        $csv = file_get_contents(dirname(__DIR__, 4).'/tests/Fixtures/BrokerImport/KotakNeoPositions.csv');
        $rows = $this->parser->parse($csv, $this->tradingDate);

        $clusters = [];
        foreach ($rows as $row) {
            $clusters[$row->clusterKey()][] = $row;
        }

        $this->assertCount(1, $clusters);
        $this->assertSame('NIFTY|2026-05-26', array_key_first($clusters));
        $this->assertCount(8, $clusters['NIFTY|2026-05-26']);
    }

    public function test_recognizes_valid_header(): void
    {
        $csv = file_get_contents(dirname(__DIR__, 4).'/tests/Fixtures/BrokerImport/KotakNeoPositions.csv');
        $this->assertTrue($this->parser->recognizes($csv));
    }

    public function test_does_not_recognize_unrelated_csv(): void
    {
        $this->assertFalse($this->parser->recognizes("a,b,c\n1,2,3\n"));
    }

    public function test_throws_on_mismatched_header(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->parser->parse("a,b,c\n1,2,3\n", $this->tradingDate);
    }

    public function test_drops_carry_forward_rows(): void
    {
        $csv = implode("\n", [
            'Name,Product Type,Avg. Price,Net Shares,Profit/Loss,Buy Qty,Buy Avg. Price,Buy Amount,Sell Qty,Sell Avg. Price,Sell Amount,Status,Carry Forward Quantity',
            'NIFTY 23500 CALL 26 MAY NSE,NRML,0.00,0,0.00,50,100.00,5000.00,0,0,0,OPEN,50',
        ]);

        $this->assertCount(0, $this->parser->parse($csv, $this->tradingDate));
    }

    public function test_drops_non_close_rows(): void
    {
        $csv = implode("\n", [
            'Name,Product Type,Avg. Price,Net Shares,Profit/Loss,Buy Qty,Buy Avg. Price,Buy Amount,Sell Qty,Sell Avg. Price,Sell Amount,Status,Carry Forward Quantity',
            'NIFTY 23500 CALL 26 MAY NSE,NRML,0.00,0,0.00,50,100.00,5000.00,50,100.00,5000.00,PENDING,0',
        ]);

        $this->assertCount(0, $this->parser->parse($csv, $this->tradingDate));
    }

    public function test_parses_mcx_commodity_option(): void
    {
        $csv = implode("\n", [
            'Name,Product Type,Avg. Price,Net Shares,Profit/Loss,Buy Qty,Buy Avg. Price,Buy Amount,Sell Qty,Sell Avg. Price,Sell Amount,Status,Carry Forward Quantity',
            'NATURALGAS 300 CALL 22 MAY MCX,NRML,0.00,0,150.00,1250,10.00,12500.00,1250,10.12,12650.00,CLOSE,0',
        ]);

        $rows = $this->parser->parse($csv, $this->tradingDate);

        $this->assertCount(1, $rows);
        $this->assertFalse($rows[0]->unparseable);
        $this->assertSame('NATURALGAS', $rows[0]->underlying);
        $this->assertSame(300, $rows[0]->strike);
        $this->assertSame('CALL', $rows[0]->optType);
        $this->assertSame('MCX', $rows[0]->exchange);
        $this->assertSame('2026-05-22', $rows[0]->expiry->format('Y-m-d'));
    }

    public function test_flags_unparseable_symbol_but_keeps_row(): void
    {
        $csv = implode("\n", [
            'Name,Product Type,Avg. Price,Net Shares,Profit/Loss,Buy Qty,Buy Avg. Price,Buy Amount,Sell Qty,Sell Avg. Price,Sell Amount,Status,Carry Forward Quantity',
            'WEIRDSYM,NRML,0.00,0,50.00,10,5.00,50.00,10,10.00,100.00,CLOSE,0',
        ]);

        $rows = $this->parser->parse($csv, $this->tradingDate);

        $this->assertCount(1, $rows);
        $this->assertTrue($rows[0]->unparseable);
        $this->assertSame('WEIRDSYM', $rows[0]->symbolRaw);
        $this->assertNull($rows[0]->underlying);
    }
}
