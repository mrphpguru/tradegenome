<?php

namespace Tests\Feature\Domain\MarketData\Capture;

use App\Domain\MarketData\DTOs\MarketQuote;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Models\OptionChainStrike;
use App\Domain\MarketData\Contracts\MarketQuoteProvider;
use App\Domain\MarketData\Providers\AbstractChainCaptureProvider;
use App\Domain\MarketData\Services\SpotReferenceResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

/**
 * Slice 1 — executable option prices.
 *
 * LTP is a last-traded print, and on an option board most strikes have not traded recently. These
 * tests fix the meaning of the new columns: best bid/ask with the size resting there, null wherever
 * the provider reported nothing, and never a fabricated zero.
 */
class OptionExecutablePriceCaptureTest extends TestCase
{
    use RefreshDatabase;

    /** The book already travels with the quote; folding must carry it through, not discard it. */
    public function test_it_records_best_bid_and_ask_with_their_sizes(): void
    {
        $rows = $this->fold([
            $this->leg(1, 24650, 'CE'),
            $this->leg(2, 24650, 'PE'),
        ], [
            1 => $this->quote(ltp: 120.5, depth: [
                'buy' => [['price' => 120.0, 'quantity' => 1200], ['price' => 119.5, 'quantity' => 800]],
                'sell' => [['price' => 121.0, 'quantity' => 900], ['price' => 121.5, 'quantity' => 1500]],
            ]),
            2 => $this->quote(ltp: 80.0, depth: [
                'buy' => [['price' => 79.5, 'quantity' => 600]],
                'sell' => [['price' => 80.5, 'quantity' => 450]],
            ]),
        ]);

        $row = $rows['24650'];

        $this->assertSame(120.0, $row['ce_bid']);
        $this->assertSame(1200, $row['ce_bid_qty']);
        $this->assertSame(121.0, $row['ce_ask']);
        $this->assertSame(900, $row['ce_ask_qty']);

        $this->assertSame(79.5, $row['pe_bid']);
        $this->assertSame(80.5, $row['pe_ask']);
        $this->assertSame(450, $row['pe_ask_qty']);

        $this->assertSame(120.5, $row['ce_ltp'], 'LTP is still recorded alongside, not replaced');
    }

    /**
     * The failure that would have been worst: feeds pad the book to five levels with price=0 rows,
     * and a naive minimum would report an ask of zero — an option that looks free, on exactly the
     * illiquid far strikes a condor is built from.
     */
    public function test_zero_padded_book_levels_never_become_a_free_option(): void
    {
        $rows = $this->fold([$this->leg(1, 25000, 'CE')], [
            1 => $this->quote(ltp: 2.0, depth: [
                'buy' => [['price' => 1.8, 'quantity' => 500], ['price' => 0, 'quantity' => 0], ['price' => 0, 'quantity' => 0]],
                'sell' => [['price' => 2.2, 'quantity' => 700], ['price' => 0, 'quantity' => 0]],
            ]),
        ]);

        $this->assertSame(2.2, $rows['25000']['ce_ask'], 'padding must not become the best ask');
        $this->assertSame(1.8, $rows['25000']['ce_bid']);
    }

    /** A side that is genuinely empty is unknown, not zero. */
    public function test_an_entirely_empty_book_side_is_null(): void
    {
        $rows = $this->fold([$this->leg(1, 25500, 'CE')], [
            1 => $this->quote(ltp: 0.5, depth: [
                'buy' => [['price' => 0, 'quantity' => 0]],
                'sell' => [['price' => 0.6, 'quantity' => 300]],
            ]),
        ]);

        $this->assertNull($rows['25500']['ce_bid'], 'no real bid observed');
        $this->assertNull($rows['25500']['ce_bid_qty']);
        $this->assertSame(0.6, $rows['25500']['ce_ask']);
    }

    /** A provider that reports no depth at all records absence, and capture still succeeds. */
    public function test_a_provider_without_depth_records_null_not_zero(): void
    {
        $rows = $this->fold([$this->leg(1, 24000, 'PE')], [
            1 => $this->quote(ltp: 45.0, depth: null),
        ]);

        $row = $rows['24000'];

        $this->assertSame(45.0, $row['pe_ltp'], 'the rest of the strike is still captured');
        foreach (['pe_bid', 'pe_ask', 'pe_bid_qty', 'pe_ask_qty'] as $column) {
            $this->assertNull($row[$column], "{$column} must be null, never 0");
        }
    }

    /** Position is not trusted: the best price wins even if the feed lists it second. */
    public function test_the_best_price_wins_regardless_of_level_order(): void
    {
        $rows = $this->fold([$this->leg(1, 24700, 'CE')], [
            1 => $this->quote(ltp: 10.0, depth: [
                'buy' => [['price' => 9.0, 'quantity' => 100], ['price' => 9.8, 'quantity' => 250]],
                'sell' => [['price' => 10.6, 'quantity' => 400], ['price' => 10.2, 'quantity' => 150]],
            ]),
        ]);

        $this->assertSame(9.8, $rows['24700']['ce_bid']);
        $this->assertSame(250, $rows['24700']['ce_bid_qty']);
        $this->assertSame(10.2, $rows['24700']['ce_ask']);
        $this->assertSame(150, $rows['24700']['ce_ask_qty']);
    }

    /** The new columns must survive the actual write, not just the fold. */
    public function test_the_executable_prices_persist_to_the_strike_row(): void
    {
        $capture = OptionChainCapture::create([
            'underlying' => 'NIFTY', 'exchange' => 'NFO', 'expiry_date' => '2026-08-18',
            'captured_at' => '2026-08-07 06:00:00', 'leg_count' => 2, 'status' => 'ok', 'source' => 'smartapi',
        ]);

        $capture->strikes()->createMany(array_values($this->fold([$this->leg(1, 24650, 'CE')], [
            1 => $this->quote(ltp: 120.5, depth: [
                'buy' => [['price' => 120.0, 'quantity' => 1200]],
                'sell' => [['price' => 121.0, 'quantity' => 900]],
            ]),
        ])));

        $stored = OptionChainStrike::where('capture_id', $capture->id)->first();

        $this->assertSame('120.0000', (string) $stored->ce_bid);
        $this->assertSame('121.0000', (string) $stored->ce_ask);
        $this->assertSame(1200, $stored->ce_bid_qty);
        $this->assertSame(900, $stored->ce_ask_qty);
        $this->assertNull($stored->pe_bid, 'the untouched side stays null');
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────

    /**
     * @param  list<object>  $legs
     * @param  array<int, MarketQuote>  $quotes
     * @return array<string, array<string, mixed>>
     */
    private function fold(array $legs, array $quotes): array
    {
        // A real subclass rather than a mock: foldStrikes is the code under test, and the four
        // abstract members it never touches are trivially satisfiable.
        $provider = new class extends AbstractChainCaptureProvider
        {
            public function __construct() {}

            public function source(): string
            {
                return 'test';
            }

            protected function quotes(): MarketQuoteProvider
            {
                throw new RuntimeException('not used by foldStrikes');
            }

            protected function exchangeFor(string $canonicalSegment): string
            {
                return $canonicalSegment;
            }

            protected function spotResolver(): SpotReferenceResolver
            {
                throw new RuntimeException('not used by foldStrikes');
            }
        };

        $method = new ReflectionMethod($provider, 'foldStrikes');
        $method->setAccessible(true);

        return $method->invoke($provider, new Collection($legs), $quotes);
    }

    private function leg(int $id, float $strike, string $type): object
    {
        return (object) ['id' => $id, 'strike_price' => $strike, 'option_type' => $type];
    }

    /** @param array<string, mixed>|null $depth */
    private function quote(float $ltp, ?array $depth): MarketQuote
    {
        return new MarketQuote(
            instrumentId: null, symbol: 'X', exchange: 'NFO', token: 'T',
            ltp: $ltp, change: 0, pctChange: 0, open: 0, high: 0, low: 0, close: 0,
            volume: 1000, oi: 5000, updatedAt: null, depth: $depth,
        );
    }
}
