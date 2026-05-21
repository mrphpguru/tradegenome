<?php

namespace Tests\Unit\Domain\BrokerImport;

use App\Domain\BrokerImport\Symbols\NseOptionSymbolParser;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class NseOptionSymbolParserTest extends TestCase
{
    private NseOptionSymbolParser $parser;

    protected function setUp(): void
    {
        $this->parser = new NseOptionSymbolParser();
    }

    public function test_parses_nifty_call_option(): void
    {
        $result = $this->parser->parse(
            'NIFTY 23500 CALL 26 MAY NSE',
            CarbonImmutable::parse('2026-05-20', 'Asia/Kolkata'),
        );

        $this->assertNotNull($result);
        $this->assertSame('NIFTY', $result->underlying);
        $this->assertSame(23500, $result->strike);
        $this->assertSame('CALL', $result->optType);
        $this->assertSame('NSE', $result->exchange);
        $this->assertSame('2026-05-26', $result->expiry->format('Y-m-d'));
    }

    public function test_parses_nifty_put_option(): void
    {
        $result = $this->parser->parse(
            'NIFTY 23650 PUT 26 MAY NSE',
            CarbonImmutable::parse('2026-05-20', 'Asia/Kolkata'),
        );

        $this->assertNotNull($result);
        $this->assertSame('PUT', $result->optType);
        $this->assertSame(23650, $result->strike);
    }

    public function test_expiry_rolls_to_next_year_when_month_is_in_the_past(): void
    {
        $result = $this->parser->parse(
            'NIFTY 23500 CALL 26 MAY NSE',
            CarbonImmutable::parse('2026-06-01', 'Asia/Kolkata'),
        );

        $this->assertNotNull($result);
        $this->assertSame('2027-05-26', $result->expiry->format('Y-m-d'));
    }

    public function test_expiry_stays_in_year_when_same_day_as_reference(): void
    {
        $result = $this->parser->parse(
            'NIFTY 23500 CALL 26 MAY NSE',
            CarbonImmutable::parse('2026-05-26', 'Asia/Kolkata'),
        );

        $this->assertNotNull($result);
        $this->assertSame('2026-05-26', $result->expiry->format('Y-m-d'));
    }

    public function test_returns_null_for_wrong_token_count(): void
    {
        $this->assertNull($this->parser->parse(
            'NIFTY 23500 CALL 26 MAY',
            CarbonImmutable::parse('2026-05-20'),
        ));
    }

    public function test_returns_null_for_unknown_option_type(): void
    {
        $this->assertNull($this->parser->parse(
            'NIFTY 23500 FUTURE 26 MAY NSE',
            CarbonImmutable::parse('2026-05-20'),
        ));
    }

    public function test_returns_null_for_unsupported_exchange(): void
    {
        $this->assertNull($this->parser->parse(
            'NATGAS 250 CALL 26 MAY MCX',
            CarbonImmutable::parse('2026-05-20'),
        ));
    }

    public function test_returns_null_for_non_numeric_strike(): void
    {
        $this->assertNull($this->parser->parse(
            'NIFTY ABCDE CALL 26 MAY NSE',
            CarbonImmutable::parse('2026-05-20'),
        ));
    }

    public function test_returns_null_for_invalid_day(): void
    {
        $this->assertNull($this->parser->parse(
            'NIFTY 23500 CALL 32 MAY NSE',
            CarbonImmutable::parse('2026-05-20'),
        ));
    }

    public function test_returns_null_for_unknown_month(): void
    {
        $this->assertNull($this->parser->parse(
            'NIFTY 23500 CALL 26 ZZZ NSE',
            CarbonImmutable::parse('2026-05-20'),
        ));
    }

    public function test_lowercase_month_is_accepted(): void
    {
        $result = $this->parser->parse(
            'NIFTY 23500 CALL 26 may NSE',
            CarbonImmutable::parse('2026-05-20', 'Asia/Kolkata'),
        );

        $this->assertNotNull($result);
        $this->assertSame('2026-05-26', $result->expiry->format('Y-m-d'));
    }
}
