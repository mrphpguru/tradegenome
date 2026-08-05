<?php

namespace Tests\Unit\Domain\MarketData\Identity;

use App\Domain\MarketData\Identity\Models\Instrument;
use App\Domain\MarketData\Identity\Services\CanonicalKeyBuilder;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CanonicalKeyBuilderTest extends TestCase
{
    private CanonicalKeyBuilder $keys;

    protected function setUp(): void
    {
        parent::setUp();
        $this->keys = new CanonicalKeyBuilder;
    }

    public function test_grammar_examples(): void
    {
        $this->assertSame('NSE:NIFTY:INDEX', $this->keys->index('NSE', 'NIFTY'));
        $this->assertSame('NSE:RELIANCE:EQ', $this->keys->equity('NSE', 'RELIANCE'));
        $this->assertSame('MCX:CRUDEOIL:CONT', $this->keys->continuous('MCX', 'CRUDEOIL'));
        $this->assertSame('NSE:NIFTY:FUT:20260825', $this->keys->future('NSE', 'NIFTY', '2026-08-25'));
        $this->assertSame('NSE:NIFTY:OPT:20260804:24000:CE', $this->keys->option('NSE', 'NIFTY', '2026-08-04', '24000.00', 'ce'));
    }

    public function test_segment_codes_map_to_venue_never_into_key(): void
    {
        $this->assertSame('NSE', $this->keys->venueFromSegment('NSE_IDX'));
        $this->assertSame('NSE', $this->keys->venueFromSegment('nse_fo'));
        $this->assertSame('NSE', $this->keys->venueFromSegment('NFO'));
        $this->assertSame('MCX', $this->keys->venueFromSegment('MCX_FUT'));
        $this->assertSame('BSE', $this->keys->venueFromSegment('bse_fo'));

        $this->assertSame(
            'NSE:NIFTY:INDEX',
            $this->keys->forKind($this->keys->venueFromSegment('NSE_IDX'), 'NIFTY', Instrument::KIND_INDEX),
        );
        $this->assertStringNotContainsString('NSE_IDX', $this->keys->forKind('NSE', 'NIFTY', Instrument::KIND_INDEX));
        $this->assertStringNotContainsString('|', $this->keys->future('NSE', 'NIFTY', '2026-08-25'));
    }

    public function test_expiry_accepts_iso_and_compact(): void
    {
        $this->assertSame('20260825', $this->keys->normalizeExpiry('2026-08-25'));
        $this->assertSame('20260825', $this->keys->normalizeExpiry('20260825'));
        $this->assertSame('NSE:NIFTY:FUT:20260825', $this->keys->future('nse', 'nifty', '20260825'));
    }

    #[DataProvider('strikeProvider')]
    public function test_strike_normalization_is_deterministic(int|float|string $input, string $expected): void
    {
        $this->assertSame($expected, $this->keys->normalizeStrike($input));
    }

    public static function strikeProvider(): array
    {
        return [
            'int' => [24000, '24000'],
            'string int' => ['24000', '24000'],
            '2dp zeros' => ['24000.00', '24000'],
            '4dp zeros' => ['24000.0000', '24000'],
            'half' => ['75.50', '75.5'],
            'float half' => [75.5, '75.5'],
            'trailing point gone' => ['100.', '100'],
            'small' => ['60.00', '60'],
            'large commodity' => ['348000.00', '348000'],
        ];
    }

    public function test_distinct_strikes_do_not_collide_after_normalize(): void
    {
        $inputs = ['100', '100.00', '1000', '1000.00', '10000', '10000.00', '24000', '24000.00', '75.5', '75.50'];
        $normalized = array_map(fn ($s) => $this->keys->normalizeStrike($s), $inputs);
        // 100 and 100.00 collapse (same contract) — that's required. Distinct contracts stay distinct.
        $this->assertSame(['100', '100', '1000', '1000', '10000', '10000', '24000', '24000', '75.5', '75.5'], $normalized);
        $this->assertCount(5, array_unique($normalized));
    }

    public function test_option_side_rejects_non_ce_pe(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->keys->option('NSE', 'NIFTY', '20260804', 24000, 'CALL');
    }

    public function test_for_kind_idempotent_rendering(): void
    {
        $a = $this->keys->forKind('NSE', 'NIFTY', Instrument::KIND_FUTURE, '2026-08-25');
        $b = $this->keys->forKind('NSE', 'NIFTY', Instrument::KIND_FUTURE, '20260825');
        $this->assertSame($a, $b);
        $this->assertSame($a, $this->keys->future('NSE', 'NIFTY', '2026-08-25'));
    }

    public function test_provider_token_never_enters_api(): void
    {
        // Builder has no token/symbol parameters on kind renderers — guard by signature shape.
        $method = new \ReflectionMethod(CanonicalKeyBuilder::class, 'option');
        $params = array_map(fn ($p) => $p->getName(), $method->getParameters());
        $this->assertSame(['venue', 'underlying', 'expiry', 'strike', 'side'], $params);
    }
}
