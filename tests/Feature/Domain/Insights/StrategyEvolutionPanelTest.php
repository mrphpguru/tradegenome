<?php

namespace Tests\Feature\Domain\Insights;

use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Insights\Enums\CardKey;
use App\Domain\Insights\Services\InsightService;
use App\Domain\Review\Enums\ExecutionReviewStatus;
use App\Domain\Review\Models\ExecutionReview;
use App\Domain\Review\Models\ExecutionReviewVersion;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Livewire\Insights\StrategyEvolutionPanel;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class StrategyEvolutionPanelTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
    }

    public function test_multi_version_strategy_yields_three_evolution_cards_with_narrative_observations(): void
    {
        $strategy = Strategy::create([
            'user_id' => $this->user->id,
            'name'    => 'Breakout',
        ]);
        $v1 = $this->makeVersion($strategy, 1, CarbonImmutable::now()->subDays(200));
        $v2 = $this->makeVersion($strategy, 2, CarbonImmutable::now()->subDays(120));
        $v3 = $this->makeVersion($strategy, 3, CarbonImmutable::now()->subDays(45));

        // v1: 3 closed trades, mean pnl +50, discipline 3/5, no scale-ins
        for ($i = 0; $i < 3; $i++) {
            $e = $this->closedExecution($v1, CarbonImmutable::now()->subDays(180 - $i), '50');
            $this->attachReviewWithDiscipline($e, 3);
        }
        // v2: 4 closed trades, mean pnl +100, discipline 4/5, 1 scale-in per trade on avg
        for ($i = 0; $i < 4; $i++) {
            $e = $this->closedExecution($v2, CarbonImmutable::now()->subDays(100 - $i), '100');
            $this->attachReviewWithDiscipline($e, 4);
        }
        // v3: 3 closed trades, mean pnl +200, discipline 5/5
        for ($i = 0; $i < 3; $i++) {
            $e = $this->closedExecution($v3, CarbonImmutable::now()->subDays(30 - $i), '200');
            $this->attachReviewWithDiscipline($e, 5);
        }

        $this->actingAs($this->user);
        $cards = app(InsightService::class)->forStrategyShow($strategy);
        $byKey = $this->indexByKey($cards);

        $this->assertCount(3, $cards, 'expected 3 evolution cards for a 3-version strategy');

        // Expectancy: should narrate 50 → 100 → 200, net +150
        $expectancy = $byKey[CardKey::ExpectancyEvolution->value];
        $this->assertTrue($expectancy->sufficientSample);
        $this->assertStringContainsString('Expectancy:', $expectancy->observation);
        $this->assertStringContainsString('+50', $expectancy->observation);
        $this->assertStringContainsString('+100', $expectancy->observation);
        $this->assertStringContainsString('+200', $expectancy->observation);
        $this->assertStringContainsString('v1', $expectancy->observation);
        $this->assertStringContainsString('v3', $expectancy->observation);
        $this->assertStringContainsString('Net change +150', $expectancy->observation);

        // Discipline: 3 → 4 → 5
        $discipline = $byKey[CardKey::DisciplineEvolution->value];
        $this->assertTrue($discipline->sufficientSample);
        $this->assertStringContainsString('Average discipline', $discipline->observation);
        $this->assertStringContainsString('3.00 in v1', $discipline->observation);
        $this->assertStringContainsString('4.00 in v2', $discipline->observation);
        $this->assertStringContainsString('5.00 in v3', $discipline->observation);

        // Scale-in: all zero in this fixture (no scale-in legs created)
        $scaleIn = $byKey[CardKey::ScaleInBehaviorShift->value];
        $this->assertTrue($scaleIn->sufficientSample);
        $this->assertStringContainsString('Average scale-in legs', $scaleIn->observation);
    }

    public function test_single_version_strategy_yields_zero_cards(): void
    {
        $strategy = Strategy::create([
            'user_id' => $this->user->id,
            'name'    => 'Solo',
        ]);
        $v1 = $this->makeVersion($strategy, 1, CarbonImmutable::now()->subDays(60));

        for ($i = 0; $i < 5; $i++) {
            $this->closedExecution($v1, CarbonImmutable::now()->subDays(50 - $i), '100');
        }

        $this->actingAs($this->user);
        $cards = app(InsightService::class)->forStrategyShow($strategy);

        $this->assertSame([], $cards, 'no evolution to narrate for single-version strategy');
    }

    public function test_multi_version_with_one_thin_cohort_shows_insufficient_sample_observation(): void
    {
        $strategy = Strategy::create([
            'user_id' => $this->user->id,
            'name'    => 'Thin',
        ]);
        $v1 = $this->makeVersion($strategy, 1, CarbonImmutable::now()->subDays(100));
        $v2 = $this->makeVersion($strategy, 2, CarbonImmutable::now()->subDays(20));

        // v1 has 4 trades, v2 has only 1 — only one version clears the threshold
        for ($i = 0; $i < 4; $i++) {
            $this->closedExecution($v1, CarbonImmutable::now()->subDays(80 - $i), '50');
        }
        $this->closedExecution($v2, CarbonImmutable::now()->subDays(10), '100');

        $this->actingAs($this->user);
        $cards = app(InsightService::class)->forStrategyShow($strategy);

        $this->assertNotEmpty($cards);
        foreach ($cards as $card) {
            $this->assertFalse($card->sufficientSample, "card {$card->key->value} should be insufficient");
            $this->assertStringContainsString('Not enough data yet', $card->observation);
        }
    }

    public function test_panel_livewire_renders_cards_in_html(): void
    {
        $strategy = Strategy::create([
            'user_id' => $this->user->id,
            'name'    => 'Breakout',
        ]);
        $v1 = $this->makeVersion($strategy, 1, CarbonImmutable::now()->subDays(100));
        $v2 = $this->makeVersion($strategy, 2, CarbonImmutable::now()->subDays(40));

        for ($i = 0; $i < 3; $i++) {
            $this->closedExecution($v1, CarbonImmutable::now()->subDays(80 - $i), '50');
        }
        for ($i = 0; $i < 3; $i++) {
            $this->closedExecution($v2, CarbonImmutable::now()->subDays(30 - $i), '120');
        }

        $this->actingAs($this->user);

        Livewire::test(StrategyEvolutionPanel::class, ['strategy' => $strategy])
            ->assertSeeHtml('How this strategy has evolved')
            ->assertSeeHtml('Expectancy across versions')
            ->assertSeeHtml('Net change +70');
    }

    public function test_panel_livewire_renders_nothing_for_single_version_strategy(): void
    {
        $strategy = Strategy::create([
            'user_id' => $this->user->id,
            'name'    => 'Solo',
        ]);
        $v1 = $this->makeVersion($strategy, 1, CarbonImmutable::now()->subDays(60));
        for ($i = 0; $i < 5; $i++) {
            $this->closedExecution($v1, CarbonImmutable::now()->subDays(50 - $i), '100');
        }

        $this->actingAs($this->user);

        Livewire::test(StrategyEvolutionPanel::class, ['strategy' => $strategy])
            ->assertDontSeeHtml('How this strategy has evolved')
            ->assertDontSeeHtml('Expectancy across versions');
    }

    public function test_panel_forbids_other_users(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $strategy = Strategy::create(['user_id' => $owner->id, 'name' => 'Private']);
        $this->makeVersion($strategy, 1, CarbonImmutable::now()->subDays(30));

        $this->actingAs($other);

        Livewire::test(StrategyEvolutionPanel::class, ['strategy' => $strategy])
            ->assertForbidden();
    }

    public function test_observations_are_descriptive_not_causal(): void
    {
        $strategy = Strategy::create(['user_id' => $this->user->id, 'name' => 'Test']);
        $v1 = $this->makeVersion($strategy, 1, CarbonImmutable::now()->subDays(100));
        $v2 = $this->makeVersion($strategy, 2, CarbonImmutable::now()->subDays(30));

        for ($i = 0; $i < 3; $i++) {
            $e = $this->closedExecution($v1, CarbonImmutable::now()->subDays(80 - $i), '50');
            $this->attachReviewWithDiscipline($e, 3);
        }
        for ($i = 0; $i < 3; $i++) {
            $e = $this->closedExecution($v2, CarbonImmutable::now()->subDays(20 - $i), '120');
            $this->attachReviewWithDiscipline($e, 4);
        }

        $this->actingAs($this->user);
        $cards = app(InsightService::class)->forStrategyShow($strategy);

        $forbidden = [
            'causes', 'caused', 'because', 'leads to', 'results in',
            'proves', 'shows that', 'significant', 'significantly',
            'bad', 'good', 'should', 'avoid', 'always', 'never',
            'aggressive', 'reckless', 'undisciplined', 'distracted',
            'better', 'worse', 'improvement', 'declined', 'gotten',
        ];
        foreach ($cards as $card) {
            foreach ($forbidden as $word) {
                $this->assertStringNotContainsStringIgnoringCase(
                    $word,
                    $card->observation,
                    "Card {$card->key->value} observation must stay descriptive — '{$word}' is interpretive/causal language."
                );
                $this->assertStringNotContainsStringIgnoringCase(
                    $word,
                    $card->title,
                    "Card {$card->key->value} title must stay descriptive — '{$word}' is interpretive/causal language."
                );
            }
        }
    }

    /** Helpers ----------------------------------------------- */

    /**
     * @param  list<\App\Domain\Insights\Cards\InsightCard>  $cards
     * @return array<string, \App\Domain\Insights\Cards\InsightCard>
     */
    private function indexByKey(array $cards): array
    {
        $out = [];
        foreach ($cards as $card) {
            $out[$card->key->value] = $card;
        }

        return $out;
    }

    private function makeVersion(Strategy $strategy, int $n, CarbonImmutable $effectiveFrom): StrategyVersion
    {
        return StrategyVersion::create([
            'strategy_id'    => $strategy->id,
            'version_number' => $n,
            'is_active'      => false,
            'effective_from' => $effectiveFrom,
        ]);
    }

    private function closedExecution(StrategyVersion $version, CarbonImmutable $closedAt, string $pnl): StrategyExecution
    {
        return StrategyExecution::create([
            'user_id'             => $this->user->id,
            'strategy_version_id' => $version->id,
            'symbol'              => 'NIFTY',
            'market'              => Market::NSE->value,
            'direction'           => Direction::Long->value,
            'status'              => ExecutionStatus::Closed->value,
            'realized_pnl'        => $pnl,
            'realized_r'          => bccomp($pnl, '0', 8) >= 0 ? '1.0' : '-1.0',
            'planned_at'          => $closedAt->subHours(2),
            'opened_at'           => $closedAt->subHour(),
            'closed_at'           => $closedAt,
        ]);
    }

    private function attachReviewWithDiscipline(StrategyExecution $exec, int $discipline): void
    {
        $review = ExecutionReview::create([
            'user_id'               => $exec->user_id,
            'strategy_execution_id' => $exec->id,
            'strategy_version_id'   => $exec->strategy_version_id,
            'status'                => ExecutionReviewStatus::Submitted->value,
        ]);
        $version = ExecutionReviewVersion::create([
            'execution_review_id' => $review->id,
            'version_number'      => 1,
            'discipline_score'    => $discipline,
            'submitted_at'        => $exec->closed_at->addHours(1),
        ]);
        $review->forceFill(['current_version_id' => $version->id])->save();
    }
}
