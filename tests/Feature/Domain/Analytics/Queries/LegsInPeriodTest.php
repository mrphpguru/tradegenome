<?php

namespace Tests\Feature\Domain\Analytics\Queries;

use App\Domain\Analytics\DTOs\Period;
use App\Domain\Analytics\DTOs\Scope;
use App\Domain\Analytics\Enums\PeriodGranularity;
use App\Domain\Analytics\Queries\LegsInPeriod;
use App\Domain\Execution\Enums\Direction;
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

class LegsInPeriodTest extends TestCase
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
            'status'              => ExecutionStatus::Open->value,
            'planned_at'          => CarbonImmutable::parse('2026-05-09 09:00:00'),
            'opened_at'           => CarbonImmutable::parse('2026-05-09 09:15:00'),
        ]);

        $this->may2026Period = new Period(
            start:       CarbonImmutable::parse('2026-05-01 00:00:00', 'Asia/Kolkata'),
            end:         CarbonImmutable::parse('2026-06-01 00:00:00', 'Asia/Kolkata'),
            granularity: PeriodGranularity::Month,
            label:       'May 2026',
        );
    }

    public function test_returns_legs_inside_period_only(): void
    {
        $inside = $this->leg('2026-05-10 10:00:00', 'entry');
        $this->leg('2026-04-25 10:00:00', 'entry'); // before
        $this->leg('2026-06-05 10:00:00', 'exit');  // after

        $result = (new LegsInPeriod)->run($this->may2026Period, new Scope($this->user->id));

        $this->assertCount(1, $result);
        $this->assertSame($inside->id, $result->first()->id);
    }

    public function test_excludes_legs_of_other_users_via_execution(): void
    {
        $other = User::factory()->create();
        $otherStrategy = Strategy::create(['user_id' => $other->id, 'name' => 'X']);
        $otherVersion  = StrategyVersion::create([
            'strategy_id' => $otherStrategy->id, 'version_number' => 1,
            'is_active' => true, 'effective_from' => now(),
        ]);
        $otherExec = StrategyExecution::create([
            'user_id'             => $other->id,
            'strategy_version_id' => $otherVersion->id,
            'symbol'              => 'NIFTY',
            'market'              => Market::NSE->value,
            'direction'           => Direction::Long->value,
            'status'              => ExecutionStatus::Open->value,
            'planned_at'          => CarbonImmutable::parse('2026-05-09 09:00:00'),
            'opened_at'           => CarbonImmutable::parse('2026-05-09 09:15:00'),
        ]);
        TradeLeg::create([
            'strategy_execution_id' => $otherExec->id,
            'kind'                  => 'entry',
            'side'                  => 'buy',
            'quantity'              => '10',
            'price'                 => '100',
            'executed_at'           => CarbonImmutable::parse('2026-05-10 10:00:00'),
        ]);

        $mine = $this->leg('2026-05-10 11:00:00', 'entry');

        $result = (new LegsInPeriod)->run($this->may2026Period, new Scope($this->user->id));

        $this->assertCount(1, $result);
        $this->assertSame($mine->id, $result->first()->id);
    }

    public function test_applies_symbol_filter_via_execution_join(): void
    {
        // Build a second execution on BANKNIFTY in the same period.
        $bn = StrategyExecution::create([
            'user_id'             => $this->user->id,
            'strategy_version_id' => $this->execution->strategy_version_id,
            'symbol'              => 'BANKNIFTY',
            'market'              => Market::NSE->value,
            'direction'           => Direction::Long->value,
            'status'              => ExecutionStatus::Open->value,
            'planned_at'          => CarbonImmutable::parse('2026-05-10 09:00:00'),
            'opened_at'           => CarbonImmutable::parse('2026-05-10 09:15:00'),
        ]);
        TradeLeg::create([
            'strategy_execution_id' => $bn->id,
            'kind'                  => 'entry',
            'side'                  => 'buy',
            'quantity'              => '5',
            'price'                 => '50000',
            'executed_at'           => CarbonImmutable::parse('2026-05-10 09:30:00'),
        ]);

        $niftyLeg = $this->leg('2026-05-10 10:00:00', 'entry');

        $result = (new LegsInPeriod)->run(
            $this->may2026Period,
            new Scope(userId: $this->user->id, symbol: 'NIFTY'),
        );

        $this->assertCount(1, $result);
        $this->assertSame($niftyLeg->id, $result->first()->id);
    }

    private function leg(string $executedAt, string $kind): TradeLeg
    {
        return TradeLeg::create([
            'strategy_execution_id' => $this->execution->id,
            'kind'                  => $kind,
            'side'                  => 'buy',
            'quantity'              => '10',
            'price'                 => '24000',
            'executed_at'           => CarbonImmutable::parse($executedAt, 'UTC'),
        ]);
    }
}
