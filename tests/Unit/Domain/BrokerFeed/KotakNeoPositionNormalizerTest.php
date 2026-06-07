<?php

namespace Tests\Unit\Domain\BrokerFeed;

use App\Domain\BrokerFeed\Providers\KotakNeo\KotakNeoPositionNormalizer;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class KotakNeoPositionNormalizerTest extends TestCase
{
    public function test_it_emits_closed_round_trips_only(): void
    {
        $positions = [
            [
                'symbol' => 'NIFTY 23500 CALL 26 MAY NSE', 'underlying' => 'NIFTY',
                'strike' => 23500, 'opt_type' => 'CALL', 'expiry' => '2026-05-26',
                'exchange' => 'NSE', 'product' => 'NRML',
                'buy_qty' => 65, 'buy_avg' => '202.80', 'sell_qty' => 65, 'sell_avg' => '216.60',
                'realized_pnl' => '897.00', 'net_qty' => 0,
            ],
            ['symbol' => 'STILL OPEN', 'net_qty' => 50, 'buy_qty' => 50, 'sell_qty' => 0], // open → skipped
            ['symbol' => 'NOTHING', 'net_qty' => 0, 'buy_qty' => 0, 'sell_qty' => 0],       // empty → skipped
        ];

        $rows = (new KotakNeoPositionNormalizer())->normalize(
            $positions,
            CarbonImmutable::parse('2026-05-26', 'Asia/Kolkata'),
        );

        $this->assertCount(1, $rows);

        $row = $rows[0];
        $this->assertSame('NIFTY 23500 CALL 26 MAY NSE', $row->symbolRaw);
        $this->assertSame(23500, $row->strike);
        $this->assertSame('CALL', $row->optType);
        $this->assertSame('NSE', $row->exchange);
        $this->assertSame(65, $row->buyQty);
        $this->assertSame('897.00', $row->realizedPnl);
        $this->assertSame('CLOSE', $row->status);
        $this->assertFalse($row->unparseable);
    }
}
