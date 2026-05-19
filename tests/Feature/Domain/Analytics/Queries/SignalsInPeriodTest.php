<?php

namespace Tests\Feature\Domain\Analytics\Queries;

use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\Enums\PeriodGranularity;
use App\Domain\Analytics\Queries\SignalsInPeriod;
use App\Domain\Behavior\Enums\BehavioralSignalCategory;
use App\Domain\Behavior\Enums\BehavioralSignalDetectionMode;
use App\Domain\Behavior\Enums\BehavioralSignalSeverity;
use App\Domain\Behavior\Enums\BehavioralSignalSource;
use App\Domain\Behavior\Enums\BehavioralSignalStatus;
use App\Domain\Behavior\Enums\BehavioralSignalTier;
use App\Domain\Behavior\Enums\BehavioralSignalType;
use App\Domain\Behavior\Models\BehavioralSignal;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SignalsInPeriodTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private StrategyExecution $execution;
    private Period $may2026Period;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $strategy = Strategy::create(['user_id' => $this->user->id, 'name' => 'S']);
        $version  = StrategyVersion::create([
            'strategy_id' => $strategy->id, 'version_number' => 1,
            'is_active' => true, 'effective_from' => now(),
        ]);
        $this->execution = StrategyExecution::create([
            'user_id'             => $this->user->id,
            'strategy_version_id' => $version->id,
            'symbol'              => 'NIFTY',
            'market'              => Market::NSE->value,
            'direction'           => Direction::Long->value,
            'status'              => ExecutionStatus::Closed->value,
            'planned_at'          => CarbonImmutable::parse('2026-05-09 09:00:00'),
            'opened_at'           => CarbonImmutable::parse('2026-05-09 09:15:00'),
            'closed_at'           => CarbonImmutable::parse('2026-05-09 15:30:00'),
        ]);

        $this->may2026Period = new Period(
            start:       CarbonImmutable::parse('2026-05-01 00:00:00', 'Asia/Kolkata'),
            end:         CarbonImmutable::parse('2026-06-01 00:00:00', 'Asia/Kolkata'),
            granularity: PeriodGranularity::Month,
            label:       'May 2026',
        );
    }

    public function test_returns_only_active_signals_inside_period(): void
    {
        $inside = $this->signal('2026-05-10 10:00:00');
        $this->signal('2026-04-25 10:00:00'); // before
        $this->signal('2026-06-05 10:00:00'); // after

        $result = (new SignalsInPeriod)->run($this->may2026Period, new Scope($this->user->id));

        $this->assertCount(1, $result);
        $this->assertSame($inside->id, $result->first()->id);
    }

    public function test_excludes_rejected_and_superseded_signals(): void
    {
        $active     = $this->signal('2026-05-10 10:00:00', status: BehavioralSignalStatus::Detected);
        $confirmed  = $this->signal('2026-05-11 10:00:00', status: BehavioralSignalStatus::Confirmed);
        $this->signal('2026-05-12 10:00:00', status: BehavioralSignalStatus::Rejected);
        $this->signal('2026-05-13 10:00:00', status: BehavioralSignalStatus::Superseded);

        $result = (new SignalsInPeriod)->run($this->may2026Period, new Scope($this->user->id));

        $this->assertCount(2, $result);
        $this->assertEqualsCanonicalizing(
            [$active->id, $confirmed->id],
            $result->pluck('id')->all(),
        );
    }

    public function test_excludes_signals_of_other_users(): void
    {
        $other = User::factory()->create();
        BehavioralSignal::create($this->signalAttrs([
            'user_id'     => $other->id,
            'detected_at' => CarbonImmutable::parse('2026-05-10 10:00:00', 'UTC'),
        ]));
        $mine = $this->signal('2026-05-11 10:00:00');

        $result = (new SignalsInPeriod)->run($this->may2026Period, new Scope($this->user->id));

        $this->assertCount(1, $result);
        $this->assertSame($mine->id, $result->first()->id);
    }

    private function signal(string $detectedAt, BehavioralSignalStatus $status = BehavioralSignalStatus::Detected): BehavioralSignal
    {
        return BehavioralSignal::create($this->signalAttrs([
            'detected_at' => CarbonImmutable::parse($detectedAt, 'UTC'),
            'status'      => $status->value,
        ]));
    }

    private function signalAttrs(array $overrides = []): array
    {
        return array_merge([
            'user_id'               => $this->user->id,
            'strategy_execution_id' => $this->execution->id,
            'strategy_version_id'   => $this->execution->strategy_version_id,
            'type'                  => BehavioralSignalType::OversizedPosition->value,
            'tier'                  => BehavioralSignalTier::Mechanical->value,
            'category'              => BehavioralSignalCategory::PositionManagement->value,
            'source'                => BehavioralSignalSource::TradeLegs->value,
            'detection_mode'        => BehavioralSignalDetectionMode::Automatic->value,
            'status'                => BehavioralSignalStatus::Detected->value,
            'confidence'            => '0.95',
            'severity'              => BehavioralSignalSeverity::High->value,
            'evidence'              => [],
        ], $overrides);
    }
}
