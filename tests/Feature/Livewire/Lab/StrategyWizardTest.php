<?php

namespace Tests\Feature\Livewire\Lab;

use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Models\StrategyDraft;
use App\Domain\Validation\Models\StrategyThesis;
use App\Livewire\Lab\StrategyWizard;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class StrategyWizardTest extends TestCase
{
    use RefreshDatabase;

    private function emaRules(): array
    {
        return [
            'indicators' => [
                ['fn' => 'ema', 'input' => 'close', 'period' => 5],
                ['fn' => 'ema', 'input' => 'close', 'period' => 20],
                ['fn' => 'ema', 'input' => 'close', 'period' => 50],
            ],
            'entry' => ['mode' => 'all', 'conditions' => [
                ['left' => 'close', 'op' => 'gt', 'right' => 'ema5'],
                ['left' => 'close', 'op' => 'gt', 'right' => 'ema20'],
                ['left' => 'close', 'op' => 'gt', 'right' => 'ema50'],
            ]],
            // the flagship exit: two consecutive closes below ema5
            'exit' => ['signal' => ['mode' => 'any', 'conditions' => [['left' => 'close', 'op' => 'lt', 'right' => 'ema5', 'consecutive' => true, 'bars' => 2]]],
                'stop' => ['type' => 'none'], 'target' => ['type' => 'none'], 'time' => ['enabled' => false, 'bars' => null]],
        ];
    }

    private function fullStudy($test): void
    {
        $test->set([
            'name' => 'EMA Triple Trend', 'source' => 'influencer', 'instrument' => 'NIFTY',
            'timeframe' => 'm1', 'direction' => 'bull', 'style' => 'intraday',
            'intent' => 'validate_claim', 'edgeThesis' => 'trend_persistence',
            'frequency' => 'intraday', 'holding' => 'hours',
            'regimeWorks' => ['trending_up', 'trending_down'], 'regimeAvoid' => ['range_bound'],
            'failMaxDd' => 15, 'failBeatFd' => true, 'capitalMode' => 'fixed', 'capitalAmount' => 100000,
            'confidence' => 7, 'predictedFailure' => 'trend_disappeared',
            'claimWinMin' => 80, 'claimWinMax' => 90,
            'expWinRate' => 80, 'expPf' => 1.5, 'expMonthlyTrades' => 120, 'expDrawdown' => 10,
        ])->set('rules', $this->emaRules());
    }

    public function test_rules_step_shows_live_plain_english_notes(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(StrategyWizard::class)
            ->set('direction', 'bull')
            ->set('rules', $this->emaRules())
            ->set('step', 5)                         // the Rules step
            ->assertSee('Enter long the moment price closes above ema5, ema20 and ema50')
            ->assertSee('Exit when for 2 bars in a row, price closes below ema5');
    }

    public function test_a_complete_study_locks_into_a_strategy_and_locked_thesis(): void
    {
        $this->actingAs(User::factory()->create());

        $test = Livewire::test(StrategyWizard::class);
        $this->fullStudy($test);
        $test->assertSet('step', 0)->call('lock')->assertRedirect();

        $strategy = StrategyDefinition::first();
        $this->assertNotNull($strategy);
        $this->assertSame('EMA Triple Trend', $strategy->name);
        $this->assertSame('bull', $strategy->ruleset['direction']);
        $this->assertArrayHasKey('ema5', $strategy->ruleset['indicators']);
        $this->assertCount(3, $strategy->ruleset['entry']['all']);
        $this->assertSame(['min' => 80, 'max' => 90, 'metric' => 'win_rate'], $strategy->metadata_json['claim']);

        // the flagship consecutive exit survived the transform
        $exit = $strategy->ruleset['exit']['signal']['any'][0];
        $this->assertArrayHasKey('consecutive', $exit);
        $this->assertSame(2, $exit['consecutive']['bars']);
        $this->assertSame('ema5', $exit['consecutive']['condition']['right']);

        $thesis = StrategyThesis::first();
        $this->assertNotNull($thesis);
        $this->assertTrue($thesis->isLocked());
        $this->assertSame('trend_persistence', $thesis->edge_thesis->value);

        // performance expectations (the fingerprint) persisted on the thesis
        $this->assertSame(80.0, $thesis->expectations()->winRatePct);
        $this->assertSame(120, $thesis->expectations()->monthlyTrades);

        $this->assertSame(0, StrategyDraft::count()); // draft consumed on lock
    }

    public function test_final_review_shows_plain_english_rules_and_deployment_readiness(): void
    {
        $this->actingAs(User::factory()->create());

        $test = Livewire::test(StrategyWizard::class);
        $this->fullStudy($test);
        $test->set('step', 8);

        $test->assertSee('Final review')
            ->assertSee('2 consecutive bars where close < ema5')   // plain English, never JSON
            ->assertSee('Why I believe this works')                // the signed hypothesis
            ->assertSee('Trend Persistence')                        // edge thesis declared
            ->assertSee('Expected')                                 // expected → actual framing
            ->assertSee('pending test')                             // actual column to be filled later
            ->assertSee('Confidence before evidence')               // behavioral-learning capture
            ->assertSee('confidence after: pending')
            ->assertSee('Deployment readiness')
            ->assertSee('Not yet')                                  // backtest/forward not done
            ->assertSee('High')                                     // confidence 7 → High tier
            ->assertDontSee('"indicators"');                        // no raw ruleset JSON exposed
    }

    public function test_lock_is_blocked_until_the_pillar_3_law_is_satisfied(): void
    {
        $this->actingAs(User::factory()->create());

        $test = Livewire::test(StrategyWizard::class);
        $this->fullStudy($test);
        $test->set('edgeThesis', null)        // remove the WHY
            ->set('regimeWorks', []);          // remove the WHERE

        $test->assertSet('step', 0);
        $messages = collect($test->viewData('blockers'))->pluck('message');
        $this->assertTrue($messages->contains('Law: state WHY it should work (edge thesis).'));
        $this->assertTrue($messages->contains('Law: state WHERE it should work (at least one regime).'));
        $test->assertViewHas('canLock', false);

        // locking anyway is a no-op (no strategy created)
        $test->call('lock');
        $this->assertSame(0, StrategyDefinition::count());
    }

    public function test_unsupported_concept_is_flagged_immediately_as_a_dsl_gap(): void
    {
        $this->actingAs(User::factory()->create());

        $test = Livewire::test(StrategyWizard::class);
        $this->fullStudy($test);
        // reference a series that was never declared
        $test->set('rules.entry.conditions.0.right', 'supertrend');

        $blockers = collect($test->viewData('blockers'));
        $this->assertTrue($blockers->contains(fn ($b) => str_contains($b['message'], 'DSL Gap')));
        $test->assertSee('DSL Gap');
    }

    public function test_both_direction_is_a_dsl_gap(): void
    {
        $this->actingAs(User::factory()->create());

        $test = Livewire::test(StrategyWizard::class);
        $this->fullStudy($test);
        $test->set('direction', 'both');

        $this->assertTrue(collect($test->viewData('blockers'))->contains(fn ($b) => str_contains($b['message'], 'DSL Gap') && $b['field'] === 'direction'));
    }

    public function test_drafts_autosave_and_resume(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $test = Livewire::test(StrategyWizard::class)->set('name', 'Half-built idea')->call('next');
        $draftId = $test->get('draftId');

        $this->assertDatabaseHas('strategy_drafts', ['id' => $draftId, 'name' => 'Half-built idea', 'current_step' => 1]);

        // resume in a fresh component instance
        Livewire::test(StrategyWizard::class, ['draft' => $draftId])
            ->assertSet('name', 'Half-built idea')
            ->assertSet('step', 1);
    }
}
