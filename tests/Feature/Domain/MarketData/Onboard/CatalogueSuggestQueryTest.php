<?php

namespace Tests\Feature\Domain\MarketData\Onboard;

use App\Domain\MarketData\Onboard\CatalogueSuggestion;
use App\Domain\MarketData\Onboard\CatalogueSuggestQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Regression cover for the onboard typeahead.
 *
 * Each case here corresponds to a defect found against the live 543k-row scrip master:
 * merged venues, bonds classified as indices, and per-strike hydration.
 *
 * @see docs/api-work/MARKET_ONBOARD_PAGE.md
 */
class CatalogueSuggestQueryTest extends TestCase
{
    use RefreshDatabase;

    private CatalogueSuggestQuery $query;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-07-20 10:00:00', 'UTC'));  // the fixtures' contracts expire Aug–Sep 2026: the catalogue keeps only unexpired ones
        $this->query = new CatalogueSuggestQuery;
    }

    public function test_it_ignores_queries_shorter_than_two_characters(): void
    {
        $this->seedRow(['symbol' => 'RELIANCE-EQ']);

        $this->assertSame([], $this->query->suggest('R'));
    }

    public function test_it_matches_from_the_start_of_the_name(): void
    {
        $this->seedRow(['symbol' => 'RELIANCE-EQ', 'name' => 'RELIANCE']);

        $this->assertNotEmpty($this->query->suggest('RELI'));
        // A left-anchored index scan is what keeps this off a full table scan.
        $this->assertSame([], $this->query->suggest('LIANCE'));
    }

    public function test_it_keeps_nse_and_bse_as_separate_suggestions(): void
    {
        $this->seedReliance();

        $hits = collect($this->query->suggest('RELIANCE'));

        $this->assertEqualsCanonicalizing(['NSE', 'BSE'], $hits->pluck('venue')->all());
    }

    public function test_it_never_mixes_expiry_calendars_across_venues(): void
    {
        $this->seedReliance();

        $nse = $this->query->findByName('RELIANCE', 'NSE');
        $bse = $this->query->findByName('RELIANCE', 'BSE');

        $this->assertSame(['2026-08-25'], array_column($nse->futureExpiries, 'date'));
        $this->assertSame(['2026-08-27'], array_column($bse->futureExpiries, 'date'));
    }

    public function test_it_prefers_nse_when_no_venue_is_given(): void
    {
        $this->seedReliance();

        $this->assertSame('NSE', $this->query->findByName('RELIANCE')->venue);
    }

    public function test_it_classifies_an_index_from_its_index_row_not_a_blank_type(): void
    {
        $this->seedRow(['name' => 'NIFTY', 'symbol' => 'NIFTY', 'instrument_type' => '', 'instrument_token' => '1']);
        $this->seedRow(['name' => 'NIFTY', 'symbol' => 'Nifty 50', 'instrument_type' => 'AMXIDX', 'instrument_token' => '2']);

        $hit = $this->query->findByName('NIFTY', 'NSE');

        $this->assertSame(CatalogueSuggestion::TYPE_INDEX, $hit->marketType);
        $this->assertTrue($hit->hasIndex);
        $this->assertFalse($hit->hasCash);
        // The index row carries the human label; the underlying key is shouty.
        $this->assertSame('Nifty 50', $hit->displayName);
    }

    public function test_it_does_not_offer_bonds_as_instruments(): void
    {
        // A blank instrument_type with a non -EQ suffix is a bond, not an index.
        $this->seedRow(['name' => '0ABCL31', 'symbol' => '0ABCL31-N0', 'instrument_type' => '', 'instrument_token' => '77']);

        $this->assertSame([], $this->query->suggest('0ABCL31'));
    }

    public function test_it_ranks_an_exact_match_above_longer_names(): void
    {
        $this->seedRow(['name' => 'ACC', 'symbol' => 'ACC-EQ', 'instrument_token' => '1']);
        $this->seedRow(['name' => 'ACCELYA', 'symbol' => 'ACCELYA-EQ', 'instrument_token' => '2']);
        $this->seedRow(['name' => 'ACCURACY', 'symbol' => 'ACCURACY-EQ', 'instrument_token' => '3']);

        $this->assertSame('ACC', $this->query->suggest('ACC')[0]->symbol);
    }

    public function test_it_reports_strike_depth_per_option_expiry(): void
    {
        $this->seedRow(['symbol' => 'RELIANCE-EQ', 'instrument_token' => '1']);
        foreach ([1000, 1100, 1200] as $i => $strike) {
            $this->seedRow([
                'exchange' => 'NFO',
                'instrument_token' => (string) (200 + $i),
                'symbol' => 'RELIANCE25AUG26'.$strike.'CE',
                'instrument_type' => 'OPTSTK',
                'expiry_date' => '2026-08-25',
                'strike_price' => $strike,
            ]);
        }

        $hit = $this->query->findByName('RELIANCE', 'NSE');

        $this->assertSame(3, $hit->optionExpiries[0]['contracts']);
    }

    public function test_it_excludes_expired_contracts(): void
    {
        $this->seedRow(['symbol' => 'RELIANCE-EQ', 'instrument_token' => '1']);
        $this->seedRow([
            'exchange' => 'NFO',
            'instrument_token' => '2',
            'symbol' => 'RELIANCE25AUG24FUT',
            'instrument_type' => 'FUTSTK',
            'expiry_date' => '2024-08-25',
        ]);

        $this->assertSame([], $this->query->findByName('RELIANCE', 'NSE')->futureExpiries);
    }

    private function seedReliance(): void
    {
        $this->seedRow(['exchange' => 'NSE', 'instrument_token' => '1', 'symbol' => 'RELIANCE-EQ']);
        $this->seedRow(['exchange' => 'BSE', 'instrument_token' => '2', 'symbol' => 'RELIANCE']);
        $this->seedRow([
            'exchange' => 'NFO', 'instrument_token' => '3', 'symbol' => 'RELIANCE25AUG26FUT',
            'instrument_type' => 'FUTSTK', 'expiry_date' => '2026-08-25',
        ]);
        $this->seedRow([
            'exchange' => 'BFO', 'instrument_token' => '4', 'symbol' => 'RELIANCE26AUGFUT',
            'instrument_type' => 'FUTSTK', 'expiry_date' => '2026-08-27',
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function seedRow(array $overrides = []): void
    {
        DB::table('instrument_master')->insert(array_merge([
            'source' => 'smartapi',
            'exchange' => 'NSE',
            'instrument_token' => '1',
            'symbol' => 'RELIANCE-EQ',
            'name' => 'RELIANCE',
            'instrument_type' => '',
            'expiry_date' => null,
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    }
}
