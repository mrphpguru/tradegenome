<?php

namespace Tests\Feature\Domain\MarketData;

use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Enums\MarketRegime;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\MarketData\Models\OptionChainCapture;
use App\Domain\MarketData\Services\MarketMatchService;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MarketMatchServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private StrategyVersion $version;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $strategy = Strategy::create(['user_id' => $this->user->id, 'name' => 'S']);
        $this->version = StrategyVersion::create([
            'strategy_id' => $strategy->id,
            'version_number' => 1,
        ]);

        // Today's market classifies as "Trending Up" (open→close +1%).
        $this->capture('09:30', 100.0);
        $this->capture('14:30', 101.0);
    }

    public function test_scores_edge_in_todays_regime_when_sample_is_sufficient(): void
    {
        // 6 NIFTY trades whose own regime matches today's (Trending Up): 5 wins, 1 loss.
        foreach (range(1, 5) as $i) {
            $this->execution(MarketRegime::TrendingUp, pnl: '100', r: '1.0');
        }
        $this->execution(MarketRegime::TrendingUp, pnl: '-50', r: '-1.0');

        // A trade in a different regime must NOT count toward today's bucket.
        $this->execution(MarketRegime::Quiet, pnl: '100', r: '1.0');

        $score = app(MarketMatchService::class)->forToday($this->user->id, 'NIFTY');

        $this->assertSame('Trending Up', $score->regimeLabel);
        $this->assertSame(6, $score->sampleSize);
        $this->assertTrue($score->sufficient);
        $this->assertNotNull($score->score);
        $this->assertEqualsWithDelta(0.83, $score->winRate, 0.01); // 5/6
    }

    public function test_cold_start_when_too_few_trades_in_regime(): void
    {
        $this->execution(MarketRegime::TrendingUp, pnl: '100', r: '1.0');
        $this->execution(MarketRegime::TrendingUp, pnl: '100', r: '1.0');

        $score = app(MarketMatchService::class)->forToday($this->user->id, 'NIFTY');

        $this->assertSame(2, $score->sampleSize);
        $this->assertFalse($score->sufficient);
        $this->assertNull($score->score);
        $this->assertTrue($score->isColdStart());
    }

    private function capture(string $istTime, float $futureRef): void
    {
        $today = CarbonImmutable::now('Asia/Kolkata')->toDateString();
        OptionChainCapture::create([
            'underlying' => 'NIFTY',
            'exchange' => 'nse_fo',
            'expiry_date' => CarbonImmutable::now('Asia/Kolkata')->addDays(7)->toDateString(),
            'captured_at' => CarbonImmutable::parse($today.' '.$istTime, 'Asia/Kolkata'),
            'future_ref' => $futureRef,
            'source' => 'kotak',
        ]);
    }

    private function execution(MarketRegime $regime, string $pnl, string $r): StrategyExecution
    {
        $closedAt = CarbonImmutable::now('UTC')->subDays(2);

        return StrategyExecution::create([
            'user_id' => $this->user->id,
            'strategy_version_id' => $this->version->id,
            'symbol' => 'NIFTY',
            'market' => Market::NSE->value,
            'direction' => Direction::Long->value,
            'market_regime' => $regime->value,
            'status' => ExecutionStatus::Closed->value,
            'realized_pnl' => $pnl,
            'realized_r' => $r,
            'planned_at' => $closedAt->subHours(2),
            'opened_at' => $closedAt->subHour(),
            'closed_at' => $closedAt,
        ]);
    }
}
