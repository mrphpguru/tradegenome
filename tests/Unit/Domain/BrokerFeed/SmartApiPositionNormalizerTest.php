<?php

namespace Tests\Unit\Domain\BrokerFeed;

use App\Domain\BrokerFeed\Providers\SmartApi\SmartApiPositionNormalizer;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class SmartApiPositionNormalizerTest extends TestCase
{
    private function normalize(array $positions): array
    {
        return (new SmartApiPositionNormalizer())
            ->normalize($positions, CarbonImmutable::parse('2026-06-06'));
    }

    public function test_maps_a_closed_position_to_a_normalized_row(): void
    {
        $rows = $this->normalize([[
            'tradingsymbol' => 'NIFTY26JUN2419500CE',
            'symbolname'    => 'NIFTY',
            'optiontype'    => 'CE',
            'expirydate'    => '26JUN2024',
            'exchange'      => 'NFO',
            'producttype'   => 'CARRYFORWARD',
            'netqty'        => '0',
            'buyqty'        => '50',
            'buyavgprice'   => '120.50',
            'sellqty'       => '50',
            'sellavgprice'  => '135.00',
            'realised'      => '725.00',
        ]]);

        $this->assertCount(1, $rows);
        $row = $rows[0];
        $this->assertSame('NIFTY26JUN2419500CE', $row->symbolRaw);
        $this->assertSame('NIFTY', $row->underlying);
        $this->assertSame('CE', $row->optType);
        $this->assertSame('NSE', $row->exchange);   // NFO → NSE
        $this->assertSame(50, $row->buyQty);
        $this->assertSame('120.50', $row->buyAvgPrice);
        $this->assertSame(50, $row->sellQty);
        $this->assertSame('135.00', $row->sellAvgPrice);
        $this->assertSame('725.00', $row->realizedPnl);
        $this->assertSame('CLOSE', $row->status);
        $this->assertFalse($row->unparseable);
    }

    public function test_skips_open_positions(): void
    {
        $rows = $this->normalize([[
            'tradingsymbol' => 'BANKNIFTY...',
            'exchange'      => 'NFO',
            'netqty'        => '25',          // still open
            'buyqty'        => '25',
            'buyavgprice'   => '100',
            'sellqty'       => '0',
            'sellavgprice'  => '0',
            'realised'      => '0',
        ]]);

        $this->assertSame([], $rows);
    }

    public function test_skips_rows_with_no_quantity(): void
    {
        $rows = $this->normalize([[
            'tradingsymbol' => 'NOOP',
            'exchange'      => 'NSE',
            'netqty'        => '0',
            'buyqty'        => '0',
            'sellqty'       => '0',
        ]]);

        $this->assertSame([], $rows);
    }

    public function test_maps_mcx_and_bse_exchanges(): void
    {
        $rows = $this->normalize([
            ['tradingsymbol' => 'CRUDEOIL', 'exchange' => 'MCX', 'netqty' => '0', 'buyqty' => '100', 'sellqty' => '100', 'buyavgprice' => '5000', 'sellavgprice' => '5050', 'realised' => '500'],
            ['tradingsymbol' => 'SENSEXOPT', 'exchange' => 'BFO', 'netqty' => '0', 'buyqty' => '20', 'sellqty' => '20', 'buyavgprice' => '100', 'sellavgprice' => '90', 'realised' => '-200'],
        ]);

        $this->assertSame('MCX', $rows[0]->exchange);
        $this->assertSame('BSE', $rows[1]->exchange);
        $this->assertSame('-200', $rows[1]->realizedPnl);
    }

    public function test_falls_back_to_pnl_when_realised_absent(): void
    {
        $rows = $this->normalize([[
            'tradingsymbol' => 'NIFTY', 'exchange' => 'NFO', 'netqty' => '0',
            'buyqty' => '50', 'sellqty' => '50', 'buyavgprice' => '10', 'sellavgprice' => '12',
            'pnl' => '100',
        ]]);

        $this->assertSame('100', $rows[0]->realizedPnl);
    }
}
