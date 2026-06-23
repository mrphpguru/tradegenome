<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\MarketData\DTOs\MarketStateReading;
use App\Domain\MarketData\DTOs\MarketStateResult;
use App\Domain\MarketData\Enums\MarketState;
use App\Domain\MarketData\Enums\StateConfidenceTier;
use App\Domain\MarketData\Enums\StateDirection;
use App\Domain\MarketData\Enums\Timeframe;
use App\Livewire\Market\Support\MarketStatePresenter;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class MarketStatePresenterTest extends TestCase
{
    private MarketStatePresenter $presenter;

    private const FORBIDDEN = [
        'because', 'should', 'aggressive', 'disciplined', 'favorable', 'reliable', 'guaranteed',
        'buy', 'sell', 'good', 'bad',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->presenter = new MarketStatePresenter;
    }

    private function makeResult(
        MarketState $state,
        StateDirection $direction = StateDirection::None,
        StateConfidenceTier $tier = StateConfidenceTier::High,
        ?MarketState $pending = null,
        ?string $reason = null,
    ): MarketStateResult {
        return new MarketStateResult(
            'NIFTY', CarbonImmutable::now(), Timeframe::M5,
            new MarketStateReading($state, $direction, 0.9, 0.9, 9.0, $tier, []),
            $pending, $pending ? 0.5 : 0.0, null, null, $reason, MarketStateResult::VERSION,
        );
    }

    public function test_state_labels_match_the_mapping_table(): void
    {
        $this->assertSame('Trend Day Up', $this->presenter->label($this->makeResult(MarketState::Trending, StateDirection::Up)));
        $this->assertSame('Trend Day Down', $this->presenter->label($this->makeResult(MarketState::Trending, StateDirection::Down)));
        $this->assertSame('Range Day', $this->presenter->label($this->makeResult(MarketState::RangeBound)));
        $this->assertSame('Expansion Phase', $this->presenter->label($this->makeResult(MarketState::Expansion)));
        $this->assertSame('Coil / Squeeze', $this->presenter->label($this->makeResult(MarketState::Compression)));
    }

    public function test_unknown_label_depends_on_reason(): void
    {
        $this->assertSame('Reading the market…', $this->presenter->label($this->makeResult(MarketState::Unknown, reason: 'WARMUP')));
        $this->assertSame('Not enough data yet', $this->presenter->label($this->makeResult(MarketState::Unknown, reason: 'STALE_DATA')));
    }

    public function test_caption_is_factual_and_null_for_unknown(): void
    {
        $this->assertSame('Moving up with follow-through', $this->presenter->caption($this->makeResult(MarketState::Trending, StateDirection::Up)));
        $this->assertNull($this->presenter->caption($this->makeResult(MarketState::Unknown, reason: 'WARMUP')));
    }

    public function test_transition_label_reflects_pending_state(): void
    {
        $this->assertSame('Starting to coil', $this->presenter->transitionLabel($this->makeResult(MarketState::Trending, pending: MarketState::Compression)));
        $this->assertNull($this->presenter->transitionLabel($this->makeResult(MarketState::Trending)));
    }

    public function test_tier_label_per_tier(): void
    {
        $this->assertSame('High', $this->presenter->tierLabel(StateConfidenceTier::High));
        $this->assertSame('Medium', $this->presenter->tierLabel(StateConfidenceTier::Medium));
        $this->assertSame('Low', $this->presenter->tierLabel(StateConfidenceTier::Low));
        $this->assertSame('—', $this->presenter->tierLabel(StateConfidenceTier::Insufficient));
    }

    public function test_contributors_map_to_engine_evidence_labels(): void
    {
        $reading = new MarketStateReading(
            MarketState::Trending, StateDirection::Up, 0.9, 0.9, 9.0, StateConfidenceTier::High,
            [new \App\Domain\MarketData\DTOs\StateEvidence('Net move 1.9× ATR over 20 bars', 0.3),
                new \App\Domain\MarketData\DTOs\StateEvidence('Directional efficiency 0.71', 0.3)],
        );
        $result = new MarketStateResult(
            'NIFTY', CarbonImmutable::now(), Timeframe::M5, $reading,
            null, 0.0, null, null, null, MarketStateResult::VERSION,
        );

        $this->assertSame(
            ['Net move 1.9× ATR over 20 bars', 'Directional efficiency 0.71'],
            $this->presenter->contributors($result),
        );
    }

    public function test_contributors_are_empty_for_unknown(): void
    {
        $this->assertSame([], $this->presenter->contributors($this->makeResult(MarketState::Unknown, reason: 'WARMUP')));
    }

    public function test_confidence_word_per_tier(): void
    {
        $this->assertSame('', $this->presenter->confidenceWord(StateConfidenceTier::High));
        $this->assertSame('developing', $this->presenter->confidenceWord(StateConfidenceTier::Medium));
        $this->assertSame('mixed / unclear', $this->presenter->confidenceWord(StateConfidenceTier::Low));
        $this->assertSame('not enough signal yet', $this->presenter->confidenceWord(StateConfidenceTier::Insufficient));
    }

    public function test_no_presenter_string_contains_forbidden_vocabulary(): void
    {
        $strings = [];
        foreach ([MarketState::Trending, MarketState::RangeBound, MarketState::Expansion, MarketState::Compression] as $state) {
            foreach ([StateDirection::Up, StateDirection::Down, StateDirection::None] as $dir) {
                $r = $this->makeResult($state, $dir);
                $strings[] = $this->presenter->label($r);
                $strings[] = (string) $this->presenter->caption($r);
            }
        }
        foreach (StateConfidenceTier::cases() as $tier) {
            $strings[] = $this->presenter->confidenceWord($tier);
        }
        foreach ([MarketState::Trending, MarketState::RangeBound, MarketState::Expansion, MarketState::Compression] as $pending) {
            $strings[] = (string) $this->presenter->transitionLabel($this->makeResult(MarketState::Trending, pending: $pending));
        }

        $blob = strtolower(implode(' | ', $strings));
        foreach (self::FORBIDDEN as $word) {
            $this->assertStringNotContainsString($word, $blob, "Presenter copy must not contain '{$word}'.");
        }
    }
}
