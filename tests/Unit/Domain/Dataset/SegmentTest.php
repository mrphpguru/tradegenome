<?php

namespace Tests\Unit\Domain\Dataset;

use App\Domain\Dataset\Enums\Segment;
use App\Domain\MarketData\Services\MarketSession;
use Tests\TestCase;

class SegmentTest extends TestCase
{
    public function test_maps_smartapi_codes_and_stored_segment_values(): void
    {
        // SmartAPI exch_seg codes
        $this->assertSame(Segment::NseFo, Segment::fromExchange('NSE'));
        $this->assertSame(Segment::NseFo, Segment::fromExchange('NFO'));
        $this->assertSame(Segment::BseFo, Segment::fromExchange('BFO'));
        $this->assertSame(Segment::McxFo, Segment::fromExchange('MCX'));
        $this->assertSame(Segment::Cds, Segment::fromExchange('CDS'));

        // Stored segment values round-trip
        $this->assertSame(Segment::McxFo, Segment::fromExchange('mcx_fo'));
        $this->assertSame(Segment::Cds, Segment::fromExchange('cds_fo'));

        // Unknown is null — callers fail loudly rather than mis-map
        $this->assertNull(Segment::fromExchange('XYZ'));
    }

    public function test_session_keys_route_to_the_right_hours(): void
    {
        $this->assertSame('nse', Segment::NseFo->sessionKey());
        $this->assertSame('nse', Segment::BseFo->sessionKey());
        $this->assertSame('mcx', Segment::McxFo->sessionKey());
        $this->assertSame('cds', Segment::Cds->sessionKey());

        // Currency hours differ from equity — the bug this fixes.
        $session = new MarketSession;
        $this->assertSame(480, $session->sessionMinutes('cds'));  // 09:00–17:00
        $this->assertSame(375, $session->sessionMinutes('nse'));  // 09:15–15:30
        $this->assertNotSame($session->sessionMinutes('cds'), $session->sessionMinutes('nse'));
    }
}
