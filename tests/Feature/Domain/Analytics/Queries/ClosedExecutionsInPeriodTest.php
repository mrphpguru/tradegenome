<?php

namespace Tests\Feature\Domain\Analytics\Queries;

use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\Enums\PeriodGranularity;
use App\Domain\Analytics\Queries\ClosedExecutionsInPeriod;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionEnvironment;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Models\TradeLeg;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClosedExecutionsInPeriodTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private StrategyVersion $version;
    private Period $may2026Period;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->version = $this->makeStrategyVersion($this->user);

        // May 2026 in Asia/Kolkata = [2026-04-30 18:30 UTC, 2026-05-31 18:30 UTC)
        $this->may2026Period = new Period(
            start:       CarbonImmutable::parse('2026-05-01 00:00:00', 'Asia/Kolkata'),
            end:         CarbonImmutable::parse('2026-06-01 00:00:00', 'Asia/Kolkata'),
            granularity: PeriodGranularity::Month,
            label:       'May 2026',
        );
    }

    public function test_returns_only_closed_executions_inside_period(): void
    {
        $inside  = $this->closedExecutionAt('2026-05-10 10:00:00', symbol: 'NIFTY');
        $this->closedExecutionAt('2026-04-15 10:00:00', symbol: 'BANKNIFTY'); // before
        $this->closedExecutionAt('2026-06-15 10:00:00', symbol: 'CRUDEOIL');  // after

        $result = (new ClosedExecutionsInPeriod)->run(
            $this->may2026Period,
            new Scope($this->user->id),
        );

        $this->assertCount(1, $result);
        $this->assertSame($inside->id, $result->first()->id);
    }

    public function test_period_window_is_half_open(): void
    {
        // On the start boundary, in user TZ: 2026-05-01 00:00 Kolkata = 2026-04-30 18:30 UTC
        $atStart = $this->closedExecutionAt('2026-04-30 18:30:00');
        // On the end boundary: 2026-06-01 00:00 Kolkata = 2026-05-31 18:30 UTC
        $atEnd   = $this->closedExecutionAt('2026-05-31 18:30:00');

        $result = (new ClosedExecutionsInPeriod)->run(
            $this->may2026Period,
            new Scope($this->user->id),
        );

        $ids = $result->pluck('id')->all();
        $this->assertContains($atStart->id, $ids, 'start boundary should be inclusive');
        $this->assertNotContains($atEnd->id, $ids, 'end boundary should be exclusive');
    }

    public function test_excludes_other_users(): void
    {
        $other        = User::factory()->create();
        $otherVersion = $this->makeStrategyVersion($other);
        $this->closedExecutionAt('2026-05-10 10:00:00', user: $other, version: $otherVersion);
        $mine = $this->closedExecutionAt('2026-05-10 11:00:00');

        $result = (new ClosedExecutionsInPeriod)->run(
            $this->may2026Period,
            new Scope($this->user->id),
        );

        $this->assertCount(1, $result);
        $this->assertSame($mine->id, $result->first()->id);
    }

    public function test_excludes_non_closed_executions(): void
    {
        // Build an Open execution with planned_at inside the window — it should NOT appear
        // because the query filters by status, not by planned_at.
        StrategyExecution::create([
            'user_id'             => $this->user->id,
            'strategy_version_id' => $this->version->id,
            'symbol'              => 'NIFTY',
            'market'              => Market::NSE->value,
            'direction'           => Direction::Long->value,
            'status'              => ExecutionStatus::Open->value,
            'planned_at'          => CarbonImmutable::parse('2026-05-10 09:00:00'),
            'opened_at'           => CarbonImmutable::parse('2026-05-10 09:15:00'),
        ]);

        $closed = $this->closedExecutionAt('2026-05-12 10:00:00');

        $result = (new ClosedExecutionsInPeriod)->run(
            $this->may2026Period,
            new Scope($this->user->id),
        );

        $this->assertCount(1, $result);
        $this->assertSame($closed->id, $result->first()->id);
    }

    public function test_applies_symbol_scope_filter(): void
    {
        $nifty = $this->closedExecutionAt('2026-05-10 10:00:00', symbol: 'NIFTY');
        $this->closedExecutionAt('2026-05-11 10:00:00', symbol: 'BANKNIFTY');

        $result = (new ClosedExecutionsInPeriod)->run(
            $this->may2026Period,
            new Scope(userId: $this->user->id, symbol: 'NIFTY'),
        );

        $this->assertCount(1, $result);
        $this->assertSame($nifty->id, $result->first()->id);
    }

    public function test_applies_environment_scope_filter(): void
    {
        $live  = $this->closedExecutionAt('2026-05-10 10:00:00', environment: ExecutionEnvironment::Live);
        $paper = $this->closedExecutionAt('2026-05-11 10:00:00', environment: ExecutionEnvironment::Paper);

        $result = (new ClosedExecutionsInPeriod)->run(
            $this->may2026Period,
            new Scope(userId: $this->user->id, environment: ExecutionEnvironment::Paper),
        );

        $this->assertCount(1, $result);
        $this->assertSame($paper->id, $result->first()->id);
    }

    public function test_eager_loads_legs_and_signals(): void
    {
        $execution = $this->closedExecutionAt('2026-05-10 10:00:00');
        TradeLeg::create([
            'strategy_execution_id' => $execution->id,
            'kind'                  => 'entry',
            'side'                  => 'buy',
            'quantity'              => '50',
            'price'                 => '24000',
            'executed_at'           => CarbonImmutable::parse('2026-05-10 09:15:00'),
        ]);

        $result = (new ClosedExecutionsInPeriod)->run(
            $this->may2026Period,
            new Scope($this->user->id),
        );

        $loaded = $result->first();
        $this->assertTrue($loaded->relationLoaded('legs'),             'legs must be eager-loaded');
        $this->assertTrue($loaded->relationLoaded('behavioralSignals'), 'behavioralSignals must be eager-loaded');
        $this->assertTrue($loaded->relationLoaded('executionReview'),   'executionReview must be eager-loaded for cognition reports');
        $this->assertCount(1, $loaded->legs);
    }

    /** Helpers ----------------------------------------------- */

    private function closedExecutionAt(
        string $closedAtUtc,
        ?User $user = null,
        ?StrategyVersion $version = null,
        string $symbol = 'NIFTY',
        ExecutionEnvironment $environment = ExecutionEnvironment::Live,
    ): StrategyExecution {
        $user    = $user    ?? $this->user;
        $version = $version ?? $this->version;
        $closedAt = CarbonImmutable::parse($closedAtUtc, 'UTC');

        return StrategyExecution::create([
            'user_id'               => $user->id,
            'strategy_version_id'   => $version->id,
            'symbol'                => $symbol,
            'market'                => Market::NSE->value,
            'direction'             => Direction::Long->value,
            'status'                => ExecutionStatus::Closed->value,
            'execution_environment' => $environment->value,
            'realized_pnl'          => '100',
            'realized_r'            => '1.0',
            'planned_at'            => $closedAt->subHours(2),
            'opened_at'             => $closedAt->subHour(),
            'closed_at'             => $closedAt,
        ]);
    }

    private function makeStrategyVersion(User $user): StrategyVersion
    {
        $strategy = Strategy::create([
            'user_id' => $user->id,
            'name'    => 'Test Strategy',
        ]);

        return StrategyVersion::create([
            'strategy_id'    => $strategy->id,
            'version_number' => 1,
            'is_active'      => true,
            'effective_from' => now(),
        ]);
    }
}
