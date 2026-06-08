<?php

namespace Tests\Feature\Livewire\Calendar;

use App\Domain\Behavior\Enums\BehavioralSignalCategory;
use App\Domain\Behavior\Enums\BehavioralSignalDetectionMode;
use App\Domain\Behavior\Enums\BehavioralSignalSource;
use App\Domain\Behavior\Enums\BehavioralSignalStatus;
use App\Domain\Behavior\Enums\BehavioralSignalTier;
use App\Domain\Behavior\Enums\BehavioralSignalType;
use App\Domain\Behavior\Models\BehavioralSignal;
use App\Domain\Evidence\Enums\EvidenceCategory;
use App\Domain\Evidence\Models\ExecutionEvidence;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Enums\LegSide;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Models\TradeLeg;
use App\Domain\Journal\Models\JournalEntry;
use App\Domain\Review\Models\ExecutionReview;
use App\Domain\Review\Models\ExecutionReviewVersion;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Livewire\Calendar\GroupDetailView;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class GroupDetailViewTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private StrategyVersion $version;
    private string $tz = 'Asia/Kolkata';

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['timezone' => $this->tz]);
        $strategy = Strategy::create(['user_id' => $this->user->id, 'name' => 'Replay Strategy']);
        $this->version = StrategyVersion::create([
            'strategy_id'    => $strategy->id,
            'version_number' => 1,
            'is_active'      => true,
            'effective_from' => now(),
        ]);
    }

    public function test_replay_renders_timeline_plan_and_reflection_surfaces(): void
    {
        $execution = $this->fullyDressedExecution();

        $this->actingAs($this->user);
        Livewire::test(GroupDetailView::class, ['cardKey' => 'e:'.$execution->id, 'date' => '2026-05-10'])
            ->assertOk()
            ->assertSee('back to')
            ->assertSee('Timeline')
            ->assertSee('Plan vs outcome')
            ->assertSee('Reflection')
            ->assertSee('Latest lesson')
            ->assertSee('Evidence');
    }

    public function test_replay_copy_uses_only_descriptive_vocabulary(): void
    {
        $this->fullyDressedExecution();
        $execution = StrategyExecution::query()->where('user_id', $this->user->id)->first();

        $this->actingAs($this->user);
        $component = Livewire::test(GroupDetailView::class, ['cardKey' => 'e:'.$execution->id, 'date' => '2026-05-10']);

        $forbidden = [
            'causes', 'caused', 'because', 'leads to', 'results in',
            'proves', 'shows that', 'significant', 'significantly',
            'should', 'avoid', 'always', 'never',
            'aggressive', 'reckless', 'disciplined', 'undisciplined',
            'better', 'worse', 'improvement', 'declined',
            'streak', 'chase', 'revenge', 'addict', 'overtraded',
        ];
        foreach ($forbidden as $word) {
            $component->assertDontSee($word, escape: false);
        }
    }

    private function fullyDressedExecution(): StrategyExecution
    {
        $closed = $this->local('2026-05-10 10:00:00');

        $execution = StrategyExecution::create([
            'user_id'             => $this->user->id,
            'strategy_version_id' => $this->version->id,
            'symbol'              => 'NIFTY',
            'market'              => Market::NSE->value,
            'direction'           => Direction::Long->value,
            'status'              => ExecutionStatus::Closed->value,
            'realized_pnl'        => '120',
            'realized_r'          => '1.00',
            'planned_entry'       => '100',
            'planned_stop'        => '95',
            'planned_target'      => '110',
            'planned_quantity'    => '50',
            'planned_at'          => $this->local('2026-05-10 09:00:00'),
            'opened_at'           => $this->local('2026-05-10 09:20:00'),
            'closed_at'           => $closed,
        ]);

        $entry = TradeLeg::create([
            'strategy_execution_id' => $execution->id,
            'kind'                  => LegKind::Entry->value,
            'side'                  => LegSide::Buy->value,
            'quantity'              => '50',
            'price'                 => '100.50',
            'executed_at'           => $this->local('2026-05-10 09:20:00'),
        ]);

        ExecutionEvidence::create([
            'user_id'               => $this->user->id,
            'strategy_execution_id' => $execution->id,
            'trade_leg_id'          => $entry->id,
            'category'              => EvidenceCategory::Setup->value,
            'disk'                  => 'local',
            'path'                  => 'evidence/test.txt',
            'original_name'         => 'setup.txt',
            'mime_type'             => 'text/plain',
            'size_bytes'            => 1000,
            'caption'               => 'Entry setup note',
            'captured_at'           => $this->local('2026-05-10 09:21:00'),
        ]);

        BehavioralSignal::create([
            'user_id'               => $this->user->id,
            'strategy_execution_id' => $execution->id,
            'strategy_version_id'   => $execution->strategy_version_id,
            'type'                  => BehavioralSignalType::PartialProfitTaken->value,
            'tier'                  => BehavioralSignalTier::Mechanical->value,
            'category'              => BehavioralSignalCategory::PositionManagement->value,
            'source'                => BehavioralSignalSource::TradeLegs->value,
            'detection_mode'        => BehavioralSignalDetectionMode::Automatic->value,
            'status'                => BehavioralSignalStatus::Detected->value,
            'confidence'            => '0.80',
            'evidence'              => [],
            'detected_at'           => $this->local('2026-05-10 09:22:00'),
        ]);

        $journal = JournalEntry::create([
            'strategy_execution_id' => $execution->id,
            'execution_notes'       => 'Logged the entry context near the moment.',
        ]);
        $journal->forceFill([
            'created_at' => $this->local('2026-05-10 09:23:00'),
            'updated_at' => $this->local('2026-05-10 09:23:00'),
        ])->save();

        $review = ExecutionReview::create([
            'user_id'               => $this->user->id,
            'strategy_execution_id' => $execution->id,
            'strategy_version_id'   => $execution->strategy_version_id,
            'status'                => 'submitted',
            'first_submitted_at'    => $closed,
            'last_submitted_at'     => $closed,
        ]);
        $version = ExecutionReviewVersion::create([
            'execution_review_id'   => $review->id,
            'version_number'        => 1,
            'followed_plan'         => 'yes',
            'dominant_emotion'      => 'calm',
            'biggest_strength_type' => 'patience',
            'lesson_learned'        => 'Kept the entry size matched to the plan.',
            'submitted_at'          => $closed,
        ]);
        $review->update(['current_version_id' => $version->id]);

        return $execution;
    }

    private function local(string $value): CarbonImmutable
    {
        return CarbonImmutable::parse($value, $this->tz)->utc();
    }
}
