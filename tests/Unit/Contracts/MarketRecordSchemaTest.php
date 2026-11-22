<?php

namespace Tests\Unit\Contracts;

use PHPUnit\Framework\TestCase;

/** The standard market record (docs/api-work/14 §3) is one file PHP and Python both read. */
class MarketRecordSchemaTest extends TestCase
{
    public function test_the_three_records_carry_the_agreed_fields(): void
    {
        $schema = json_decode((string) file_get_contents(__DIR__.'/../../../contracts/market_record.schema.json'), true, flags: JSON_THROW_ON_ERROR);
        $required = fn (string $record) => $schema['$defs'][$record]['required'];

        $this->assertSame(['record', 'instrument_id', 'granularity', 'open_time', 'open', 'high', 'low', 'close', 'provider',
            'received_at', 'state', 'revision'], $required('bar'));
        $this->assertSame(['record', 'instrument_id', 'time', 'ltp', 'provider', 'received_at'], $required('quote'));
        $this->assertSame(['record', 'instrument_id', 'time', 'price', 'size', 'provider', 'received_at'], $required('trade'));
        $this->assertSame(['provisional', 'final'], $schema['$defs']['bar']['properties']['state']['enum']);
    }
}
