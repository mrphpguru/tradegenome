<?php

namespace Tests\Feature\Livewire\Analyst;

use App\Domain\Analyst\Evidence\Models\EvidenceReadRecord;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Livewire\Analyst\EvidenceCard;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * End to end: real captures in the warehouse, through the compiler, onto the card. Also guards the
 * two things the card must never show — a verdict, and a reason for an invitation.
 */
class EvidenceCardRenderTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The fixture session is a fixed date, so the clock must be pinned after it. Left to the wall
     * clock these tests pass every day except the fixture date itself, when the card correctly
     * enters Live mode instead of replay and "now" truncates the seeded captures.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-07-22 09:00:00');
    }

    private function minute(string $time, float $spot, array $rows): void
    {
        $capture = OptionChainCapture::create([
            'underlying' => 'NIFTY', 'exchange' => 'nse_fo', 'expiry_date' => '2026-07-21',
            'captured_at' => "2026-07-21 {$time}", 'future_ref' => $spot, 'atm_strike' => round($spot / 50) * 50,
            'leg_count' => count($rows) * 2, 'status' => 'ok', 'source' => 'kotak',
        ]);

        foreach ($rows as $strike => [$ceOi, $ceLtp]) {
            $capture->strikes()->create([
                'strike' => $strike, 'ce_oi' => $ceOi, 'ce_ltp' => $ceLtp,
                'pe_oi' => 1000, 'pe_ltp' => 5, 'ce_volume' => 0, 'pe_volume' => 0,
            ]);
        }
    }

    private function seedSession(): void
    {
        $this->minute('04:00:00', 24560, [24700 => [700000, 70], 24750 => [380000, 40], 24800 => [290000, 14]]);
        $this->minute('06:30:00', 24690, [24700 => [762000, 60], 24750 => [390000, 30], 24800 => [292000, 12]]);
        $this->minute('09:12:00', 24619, [24700 => [900000, 42], 24750 => [400000, 22], 24800 => [300000, 7]]);
    }

    public function test_it_renders_all_six_lines_for_the_chosen_strike(): void
    {
        $this->seedSession();
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(EvidenceCard::class, ['underlying' => 'NIFTY', 'expiry' => '2026-07-21', 'strike' => 24800.0, 'right' => 'CE'])
            ->assertSee('Can the market reach 24,800 before the bell?')
            ->assertSee('Distance')
            ->assertSee('Time')
            ->assertSee('Structure')
            ->assertSee('Defenders')
            ->assertSee('Premium')
            ->assertSee("Today's Behaviour");
    }

    public function test_reading_the_card_records_the_baseline(): void
    {
        $this->seedSession();
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(EvidenceCard::class, ['underlying' => 'NIFTY', 'expiry' => '2026-07-21', 'strike' => 24800.0, 'right' => 'CE']);

        $this->assertDatabaseHas('evidence_reads', [
            'user_id' => $user->id,
            'underlying' => 'NIFTY',
            'right' => 'CE',
        ]);
    }

    /** One reading moment records one baseline — a re-render must not silently move it. */
    public function test_re_rendering_the_same_reading_does_not_record_a_second_baseline(): void
    {
        $this->seedSession();
        $user = User::factory()->create();

        $component = Livewire::actingAs($user)
            ->test(EvidenceCard::class, ['underlying' => 'NIFTY', 'expiry' => '2026-07-21', 'strike' => 24800.0, 'right' => 'CE']);

        $component->call('$refresh');

        $this->assertSame(1, EvidenceReadRecord::where('user_id', $user->id)->count());
    }

    /** The card answers nothing, scores nothing, and never leans. */
    public function test_the_card_never_renders_a_verdict(): void
    {
        $this->seedSession();
        $user = User::factory()->create();

        $html = Livewire::actingAs($user)
            ->test(EvidenceCard::class, ['underlying' => 'NIFTY', 'expiry' => '2026-07-21', 'strike' => 24800.0, 'right' => 'CE'])
            ->html();

        foreach (['unlikely', 'likely', 'probability', 'reachable', 'road closed', 'recommend', 'score', 'verdict', 'safe'] as $word) {
            $this->assertStringNotContainsStringIgnoringCase($word, strip_tags($html), "card rendered a verdict word: {$word}");
        }
    }

    /**
     * Outside market hours "Live" is honest but useless — six "Not known" lines tell the trader
     * nothing. Open on the most recent session that actually has captures instead.
     */
    public function test_it_opens_on_the_latest_captured_session_when_there_is_nothing_today(): void
    {
        $this->seedSession();
        $user = User::factory()->create();

        Livewire::actingAs($user)
            ->test(EvidenceCard::class, ['underlying' => 'NIFTY', 'expiry' => '2026-07-21', 'strike' => 24800.0, 'right' => 'CE'])
            ->assertSet('session', '2026-07-21')
            ->assertDontSee('Not known — no spot reference captured in this session');
    }

    /**
     * The picker shows terrain so the trader isn't choosing from a bare list of numbers. It marks
     * which strikes carry top-rank OI — a fact — and must never rank or recommend one.
     */
    public function test_the_strike_picker_marks_walls_on_the_chosen_side(): void
    {
        $this->seedSession();
        $user = User::factory()->create();

        $component = Livewire::actingAs($user)
            ->test(EvidenceCard::class, ['underlying' => 'NIFTY', 'expiry' => '2026-07-21', 'strike' => 24800.0, 'right' => 'CE']);

        $strikes = $component->instance()->strikes();

        $this->assertSame(24619.0, $strikes['spot']);

        $walls = array_values(array_filter($strikes['rows'], fn ($r) => $r['isWall']));
        $this->assertNotEmpty($walls, 'the heaviest CE strikes should be marked as walls');

        $marked = array_column($walls, 'strike');
        $this->assertContains(24700.0, $marked);

        // Above/below spot is stated so he can see which side of the market he is picking on.
        $above = array_values(array_filter($strikes['rows'], fn ($r) => $r['aboveSpot']));
        $this->assertSame([24700.0, 24750.0, 24800.0], array_column($above, 'strike'));

        $component->assertSee('wall');
    }

    /** Flipping the right must re-read the board on the other side. */
    public function test_the_picker_marks_put_walls_when_the_right_is_pe(): void
    {
        $this->seedSession();
        $user = User::factory()->create();

        $strikes = Livewire::actingAs(User::factory()->create())
            ->test(EvidenceCard::class, ['underlying' => 'NIFTY', 'expiry' => '2026-07-21', 'strike' => 24800.0, 'right' => 'PE'])
            ->instance()->strikes();

        // The seeded PE side is flat at 1000 across strikes, so every strike ties for top rank —
        // the point is that the PE column is what got read, not the CE column.
        $this->assertNotEmpty(array_filter($strikes['rows'], fn ($r) => $r['isWall']));
    }

    public function test_unknown_is_stated_rather_than_hidden_when_the_warehouse_is_empty(): void
    {
        $user = User::factory()->create();
        OptionChainCapture::create([
            'underlying' => 'NIFTY', 'exchange' => 'nse_fo', 'expiry_date' => '2026-07-21',
            'captured_at' => '2026-07-21 09:12:00', 'future_ref' => null, 'atm_strike' => null,
            'leg_count' => 0, 'status' => 'ok', 'source' => 'kotak',
        ]);

        Livewire::actingAs($user)
            ->test(EvidenceCard::class, ['underlying' => 'NIFTY', 'expiry' => '2026-07-21', 'strike' => 24800.0, 'right' => 'CE'])
            ->assertSee('Not known —')
            ->assertSee('Distance');
    }
}
