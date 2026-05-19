<?php

namespace Tests\Feature\Domain\Insights;

use App\Domain\Insights\Cards\EntryRhythmCard;
use App\Domain\Insights\Cards\FormErgonomicsCard;
use App\Domain\Insights\Cards\ReflectionRhythmCard;
use App\Domain\Insights\Enums\CardKey;
use App\Domain\Insights\Services\InsightService;
use App\Domain\WorkflowEvents\Models\WorkflowEvent;
use App\Livewire\Insights\WorkflowReflectionInsights;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * AN-2 Surface 4 — workflow rhythm awareness on the trader dashboard.
 *
 * Three things matter most here: the cards always appear (never
 * silently hide), the wording is rhythm-oriented (never accusatory),
 * and the period is correctly anchored to "last 7 days" so old events
 * don't bleed in.
 */
class WorkflowReflectionInsightsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
    }

    public function test_three_cards_always_appear_even_with_zero_data(): void
    {
        // No workflow events at all
        $this->actingAs($this->user);
        $cards = app(InsightService::class)->forWorkflowReflection($this->user);

        $this->assertCount(3, $cards);
        $byKey = $this->indexByKey($cards);

        $this->assertInstanceOf(ReflectionRhythmCard::class, $byKey[CardKey::ReflectionRhythm->value]);
        $this->assertInstanceOf(EntryRhythmCard::class,      $byKey[CardKey::EntryRhythm->value]);
        $this->assertInstanceOf(FormErgonomicsCard::class,   $byKey[CardKey::FormErgonomics->value]);

        // All three are insufficient → all three carry "Not enough data yet"
        foreach ($cards as $card) {
            $this->assertFalse($card->sufficientSample, "{$card->key->value} should be insufficient with zero data");
            $this->assertStringContainsString('Not enough data yet', $card->observation);
        }
    }

    public function test_reflection_rhythm_narrates_median_after_three_close_journal_pairs(): void
    {
        // 3 close → journal pairings, lags 10, 20, 60 minutes (median = 20)
        $this->pair('execution.closed', 'journal.saved', '2026-05-18 10:00:00', '2026-05-18 10:10:00', subjectId: 100);
        $this->pair('execution.closed', 'journal.saved', '2026-05-18 11:00:00', '2026-05-18 11:20:00', subjectId: 101);
        $this->pair('execution.closed', 'journal.saved', '2026-05-18 12:00:00', '2026-05-18 13:00:00', subjectId: 102);

        $card = $this->forKey(CardKey::ReflectionRhythm);

        $this->assertTrue($card->sufficientSample);
        $this->assertStringContainsString('Reviews usually arrived within 20 min of close', $card->observation);
        $this->assertStringContainsString('median over 3 reflections', $card->observation);
        $this->assertStringContainsString('last 7 days', $card->observation);
    }

    public function test_entry_rhythm_narrates_median_seconds_open_to_first_action(): void
    {
        // 3 open → leg_added pairs: 30s, 60s, 120s (median 60s)
        $this->pair('execution.opened', 'execution.leg_added', '2026-05-18 14:00:00', '2026-05-18 14:00:30', subjectId: 200);
        $this->pair('execution.opened', 'execution.leg_added', '2026-05-18 15:00:00', '2026-05-18 15:01:00', subjectId: 201);
        $this->pair('execution.opened', 'execution.leg_added', '2026-05-18 16:00:00', '2026-05-18 16:02:00', subjectId: 202);

        $card = $this->forKey(CardKey::EntryRhythm);

        $this->assertTrue($card->sufficientSample);
        $this->assertStringContainsString('Median 60 seconds from open to first follow-up action', $card->observation);
        $this->assertStringContainsString('n=3 executions, last 7 days', $card->observation);
    }

    public function test_form_ergonomics_blames_the_form_not_the_trader(): void
    {
        // 2 failures + 8 successes = 10 attempts, 20% rate
        for ($i = 0; $i < 2; $i++) {
            $this->event('execution.action_failed', '2026-05-18 09:00:00');
        }
        foreach (['execution.planned', 'execution.opened', 'execution.leg_added', 'execution.closed', 'execution.planned', 'execution.opened', 'execution.cancelled', 'execution.abandoned'] as $verb) {
            $this->event($verb, '2026-05-18 09:00:00', subjectId: rand(300, 999));
        }

        $card = $this->forKey(CardKey::FormErgonomics);

        $this->assertTrue($card->sufficientSample);
        $this->assertStringContainsString('20% of form actions did not complete on first attempt', $card->observation);
        $this->assertStringContainsString('n=10 attempts', $card->observation);

        // Critical framing check: the language must point at the FORM, not the trader.
        $this->assertStringNotContainsStringIgnoringCase('you ', $card->observation);
        $this->assertStringNotContainsStringIgnoringCase('your form', $card->observation);
        $this->assertStringNotContainsStringIgnoringCase('clicked', $card->observation);
    }

    public function test_form_ergonomics_with_zero_failures_says_so_cleanly(): void
    {
        // 5 successful attempts, zero failures
        foreach (['execution.planned', 'execution.opened', 'execution.leg_added', 'execution.closed', 'execution.planned'] as $verb) {
            $this->event($verb, '2026-05-18 09:00:00', subjectId: rand(400, 999));
        }

        $card = $this->forKey(CardKey::FormErgonomics);

        $this->assertTrue($card->sufficientSample);
        $this->assertStringContainsString('No form action failures in the last 7 days', $card->observation);
    }

    public function test_old_events_outside_seven_day_window_do_not_count(): void
    {
        // Pairing 30 days ago — should NOT appear in the last-7-day rhythm
        $this->pair('execution.closed', 'journal.saved', '2026-04-18 10:00:00', '2026-04-18 10:10:00', subjectId: 500);

        $card = $this->forKey(CardKey::ReflectionRhythm);

        $this->assertFalse($card->sufficientSample, 'old events should not lift sample size into the sufficient range');
    }

    public function test_observations_avoid_surveillance_and_judgmental_vocabulary(): void
    {
        // Seed enough data for all three cards to render their "sufficient" observation
        for ($i = 0; $i < 5; $i++) {
            $this->pair('execution.closed', 'journal.saved', "2026-05-1{$i} 10:00:00", "2026-05-1{$i} 10:15:00", subjectId: 600 + $i);
            $this->pair('execution.opened', 'execution.leg_added', "2026-05-1{$i} 14:00:00", "2026-05-1{$i} 14:01:00", subjectId: 700 + $i);
        }
        for ($i = 0; $i < 6; $i++) {
            $this->event('execution.planned', '2026-05-18 09:00:00', subjectId: 800 + $i);
        }

        $cards = $this->cards();

        // Extra-strict vocab list for THIS surface — these words turn rhythm
        // descriptions into surveillance / personal-trait judgments.
        $forbidden = [
            // standard non-causal guard
            'causes', 'caused', 'because', 'leads to', 'results in',
            'proves', 'significant', 'should', 'avoid',
            // surveillance / behavior-monitoring
            'monitoring', 'monitored', 'surveillance', 'tracking you',
            // trait-language
            'tend', 'tendency', 'often', 'rarely', 'consistently',
            'usually slow', 'usually late', 'delay', 'delays',
            'habit', 'habitually', 'pattern of', 'prone to',
            // value-judgment
            'bad', 'good', 'better', 'worse', 'poor', 'excellent',
            'fast', 'slow', 'hesitant', 'hesitation',
        ];
        foreach ($cards as $card) {
            foreach ($forbidden as $word) {
                $this->assertStringNotContainsStringIgnoringCase(
                    $word,
                    $card->observation,
                    "Card {$card->key->value} observation must stay rhythm-oriented — '{$word}' is surveillance/judgmental language."
                );
                $this->assertStringNotContainsStringIgnoringCase(
                    $word,
                    $card->title,
                    "Card {$card->key->value} title must stay rhythm-oriented — '{$word}' is surveillance/judgmental language."
                );
            }
        }
    }

    public function test_livewire_panel_renders_cards_in_html(): void
    {
        // 3 reflection pairs so the ReflectionRhythm card is sufficient
        $this->pair('execution.closed', 'journal.saved', '2026-05-18 10:00:00', '2026-05-18 10:10:00', subjectId: 900);
        $this->pair('execution.closed', 'journal.saved', '2026-05-18 11:00:00', '2026-05-18 11:20:00', subjectId: 901);
        $this->pair('execution.closed', 'journal.saved', '2026-05-18 12:00:00', '2026-05-18 13:00:00', subjectId: 902);

        $this->actingAs($this->user);

        Livewire::test(WorkflowReflectionInsights::class)
            ->assertSeeHtml('Workflow rhythm — last 7 days')
            ->assertSeeHtml('Reviews usually arrived within 20 min of close');
    }

    /** Helpers ----------------------------------------------- */

    /**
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

    /**
     * @return list<\App\Domain\Insights\Cards\InsightCard>
     */
    private function cards(): array
    {
        $this->actingAs($this->user);

        return app(InsightService::class)->forWorkflowReflection($this->user);
    }

    private function forKey(CardKey $key): \App\Domain\Insights\Cards\InsightCard
    {
        $cards = $this->cards();
        foreach ($cards as $card) {
            if ($card->key === $key) {
                return $card;
            }
        }
        $this->fail("No card with key {$key->value}");
    }

    private function event(string $type, string $happenedAt, ?int $subjectId = null): WorkflowEvent
    {
        // Anchor events to "today" so the 7-day window always includes them.
        // Using fixed dates in the original would require Carbon::setTestNow(),
        // which other tests in this class don't need.
        $instant = CarbonImmutable::now()->setTimeFromTimeString(
            CarbonImmutable::parse($happenedAt)->format('H:i:s')
        )->subDays(2);

        return WorkflowEvent::create([
            'user_id'      => $this->user->id,
            'event_type'   => $type,
            'subject_type' => $subjectId !== null ? 'execution' : null,
            'subject_id'   => $subjectId,
            'context'      => [],
            'session_hash' => str_repeat('a', 64),
            'happened_at'  => $instant,
        ]);
    }

    private function pair(
        string $firstType,
        string $secondType,
        string $firstAt,
        string $secondAt,
        ?int $subjectId = null,
    ): void {
        $firstInstant  = CarbonImmutable::parse($firstAt);
        $secondInstant = CarbonImmutable::parse($secondAt);

        // Shift both to "now - 2 days" while preserving their lag
        $base = CarbonImmutable::now()->subDays(2);
        $offsetSeconds = $secondInstant->getTimestamp() - $firstInstant->getTimestamp();

        WorkflowEvent::create([
            'user_id'      => $this->user->id,
            'event_type'   => $firstType,
            'subject_type' => 'execution',
            'subject_id'   => $subjectId,
            'context'      => [],
            'session_hash' => str_repeat('a', 64),
            'happened_at'  => $base,
        ]);
        WorkflowEvent::create([
            'user_id'      => $this->user->id,
            'event_type'   => $secondType,
            'subject_type' => 'execution',
            'subject_id'   => $subjectId,
            'context'      => [],
            'session_hash' => str_repeat('a', 64),
            'happened_at'  => $base->addSeconds($offsetSeconds),
        ]);
    }
}
