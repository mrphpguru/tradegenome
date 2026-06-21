<?php

namespace Tests\Feature\Domain\MarketData\Opportunity;

use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Enums\MarketRegime;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\MarketData\Opportunity\Services\OpportunityReliabilityService;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OpportunityReliabilityServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private StrategyVersion $version;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $strategy = Strategy::create(['user_id' => $this->user->id, 'name' => 'S']);
        $this->version = StrategyVersion::create(['strategy_id' => $strategy->id, 'version_number' => 1]);
    }

    public function test_reports_win_rate_and_sample_when_sufficient(): void
    {
        // 6 closed NIFTY trades: 5 wins, 1 loss → 83% over 6.
        foreach (range(1, 5) as $i) {
            $this->execution($this->user->id, pnl: '100', r: '1.0');
        }
        $this->execution($this->user->id, pnl: '-50', r: '-1.0');

        $reliability = app(OpportunityReliabilityService::class)->forInstrument($this->user->id, 'NIFTY');

        $this->assertTrue($reliability->sufficient);
        $this->assertSame(6, $reliability->sampleSize);
        $this->assertEqualsWithDelta(0.83, $reliability->winRate, 0.01);
        $this->assertSame(83, $reliability->winRatePercent());
    }

    public function test_insufficient_below_the_sample_floor(): void
    {
        $this->execution($this->user->id, pnl: '100', r: '1.0');
        $this->execution($this->user->id, pnl: '100', r: '1.0');

        $reliability = app(OpportunityReliabilityService::class)->forInstrument($this->user->id, 'NIFTY');

        $this->assertFalse($reliability->sufficient);
        $this->assertSame(2, $reliability->sampleSize);
        $this->assertNull($reliability->winRate);
        $this->assertNull($reliability->winRatePercent());
    }

    public function test_is_user_scoped(): void
    {
        $other = User::factory()->create();
        $otherStrategy = Strategy::create(['user_id' => $other->id, 'name' => 'O']);
        $otherVersion = StrategyVersion::create(['strategy_id' => $otherStrategy->id, 'version_number' => 1]);

        // Another user's 6 trades must not bleed into this user's reliability.
        foreach (range(1, 6) as $i) {
            $this->execution($other->id, pnl: '100', r: '1.0', versionId: $otherVersion->id);
        }

        $reliability = app(OpportunityReliabilityService::class)->forInstrument($this->user->id, 'NIFTY');

        $this->assertSame(0, $reliability->sampleSize);
        $this->assertFalse($reliability->sufficient);
    }

    private function execution(int $userId, string $pnl, string $r, ?int $versionId = null): StrategyExecution
    {
        $closedAt = CarbonImmutable::now('UTC')->subDays(2);

        return StrategyExecution::create([
            'user_id' => $userId,
            'strategy_version_id' => $versionId ?? $this->version->id,
            'symbol' => 'NIFTY',
            'market' => Market::NSE->value,
            'direction' => Direction::Long->value,
            'market_regime' => MarketRegime::TrendingUp->value,
            'status' => ExecutionStatus::Closed->value,
            'realized_pnl' => $pnl,
            'realized_r' => $r,
            'planned_at' => $closedAt->subHours(2),
            'opened_at' => $closedAt->subHour(),
            'closed_at' => $closedAt,
        ]);
    }
}
