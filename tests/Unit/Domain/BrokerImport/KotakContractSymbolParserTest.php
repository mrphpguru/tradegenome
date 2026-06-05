<?php

namespace Tests\Unit\Domain\BrokerImport;

use App\Domain\BrokerImport\Symbols\KotakContractSymbolParser;
use PHPUnit\Framework\TestCase;

class KotakContractSymbolParserTest extends TestCase
{
    private KotakContractSymbolParser $parser;

    protected function setUp(): void
    {
        $this->parser = new KotakContractSymbolParser();
    }

    public function test_parses_nse_index_call(): void
    {
        $r = $this->parser->parse('OPTIDX NIFTY 26/MAY/26 23600 CE');

        $this->assertNotNull($r);
        $this->assertSame('NIFTY', $r->underlying);
        $this->assertSame(23600, $r->strike);
        $this->assertSame('CALL', $r->optType);
        $this->assertSame('NSE', $r->exchange);
        $this->assertSame('2026-05-26', $r->expiry->format('Y-m-d'));
    }

    public function test_parses_nse_index_put(): void
    {
        $r = $this->parser->parse('OPTIDX NIFTY 26/MAY/26 22000 PE');

        $this->assertSame('PUT', $r->optType);
        $this->assertSame(22000, $r->strike);
        $this->assertSame('NSE', $r->exchange);
    }

    public function test_parses_mcx_commodity_option_with_exchange_suffix(): void
    {
        $r = $this->parser->parse('OPTFUT NATURALGAS 22/MAY/26 300 CE-MCX');

        $this->assertSame('NATURALGAS', $r->underlying);
        $this->assertSame(300, $r->strike);
        $this->assertSame('CALL', $r->optType);
        $this->assertSame('MCX', $r->exchange);
        $this->assertSame('2026-05-22', $r->expiry->format('Y-m-d'));
    }

    public function test_optfut_without_suffix_infers_mcx(): void
    {
        $r = $this->parser->parse('OPTFUT NATGASMINI 22/MAY/26 320 CE');

        $this->assertSame('NATGASMINI', $r->underlying);
        $this->assertSame('MCX', $r->exchange);
    }

    public function test_returns_null_for_wrong_token_count(): void
    {
        $this->assertNull($this->parser->parse('NIFTY 23600 CE'));
    }

    public function test_returns_null_for_unknown_segment(): void
    {
        $this->assertNull($this->parser->parse('FUTIDX NIFTY 26/MAY/26 23600 CE'));
    }

    public function test_returns_null_for_unknown_type(): void
    {
        $this->assertNull($this->parser->parse('OPTIDX NIFTY 26/MAY/26 23600 XX'));
    }

    public function test_returns_null_for_non_numeric_strike(): void
    {
        $this->assertNull($this->parser->parse('OPTIDX NIFTY 26/MAY/26 ABCDE CE'));
    }

    public function test_returns_null_for_bad_month(): void
    {
        $this->assertNull($this->parser->parse('OPTIDX NIFTY 26/ZZZ/26 23600 CE'));
    }
}
