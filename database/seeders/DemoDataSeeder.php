<?php

namespace Database\Seeders;

use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionEnvironment;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Enums\LegSide;
use App\Domain\Execution\Enums\MarketRegime;
use App\Domain\Execution\Enums\SessionType;
use App\Domain\Execution\Models\ExecutionGroup;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Models\TradeLeg;
use App\Domain\Execution\Support\PnlCalculator;
use App\Domain\Journal\Enums\EmotionState;
use App\Domain\Journal\Enums\SetupType;
use App\Domain\Journal\Models\JournalEntry;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Coherent demo dataset for local dev / staging walkthroughs.
 *
 * Idempotent: skips strategy/execution generation if the demo user already
 * has strategies. Re-running creates the user but does not duplicate trades.
 */
class DemoDataSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            $user = $this->seedDemoUser();

            if (Strategy::where('user_id', $user->id)->exists()) {
                $this->command?->info('Demo user already has strategies — skipping execution seed.');
                return;
            }

            [$orb, $vwap] = $this->seedStrategies($user);
            $orbV1  = $this->seedActiveVersion($orb,  'Opening 30m breakout, retest entry, 1R stop');
            $vwapV1 = $this->seedActiveVersion($vwap, 'Reversion to VWAP from extended ATR distance');

            $morningBatch = ExecutionGroup::create([
                'user_id'             => $user->id,
                'strategy_version_id' => $orbV1->id,
                'label'               => 'Morning breakout batch',
                'notes'               => 'Three correlated MCX entries on opening range break.',
                'decided_at'          => Carbon::now()->subDays(3)->setTime(9, 15),
            ]);

            $this->seedExecutions($user, $orbV1, $vwapV1, $morningBatch);
        });
    }

    private function seedDemoUser(): User
    {
        return User::firstOrCreate(
            ['email' => 'demo@tradegenome.test'],
            [
                'name'              => 'Demo Trader',
                'password'          => Hash::make('password'),
                'email_verified_at' => Carbon::now(),
            ],
        );
    }

    /**
     * @return array{0: Strategy, 1: Strategy}
     */
    private function seedStrategies(User $user): array
    {
        $orb = Strategy::create([
            'user_id'     => $user->id,
            'name'        => 'Opening Range Breakout',
            'description' => 'Trade breakouts of the first 30 minutes of session range.',
        ]);

        $vwap = Strategy::create([
            'user_id'     => $user->id,
            'name'        => 'VWAP Reversion',
            'description' => 'Mean-reversion entries on extended moves from VWAP.',
        ]);

        return [$orb, $vwap];
    }

    private function seedActiveVersion(Strategy $strategy, string $entryRules): StrategyVersion
    {
        return StrategyVersion::create([
            'strategy_id'    => $strategy->id,
            'version_number' => 1,
            'entry_rules'    => $entryRules,
            'exit_rules'     => 'Target 2R or trail at 20-period EMA, whichever first.',
            'risk_rules'     => 'Max 1% account risk per execution. No adds beyond 1.5R.',
            'timeframe'      => '5m',
            'markets'        => [Market::MCX->value, Market::NSE->value],
            'is_active'      => true,
            'effective_from' => Carbon::now()->subDays(14),
        ]);
    }

    private function seedExecutions(
        User $user,
        StrategyVersion $orbV1,
        StrategyVersion $vwapV1,
        ExecutionGroup $morningBatch,
    ): void {
        // 1. Closed winner — long CRUDEOIL via ORB, in morning batch
        $this->closedExecution(
            user: $user, version: $orbV1, group: $morningBatch,
            symbol: 'CRUDEOIL', direction: Direction::Long,
            qty: '100', plannedEntry: '6850.00', stop: '6820.00', target: '6920.00',
            entryFill: '6852.00', exitFill: '6915.00',
            daysAgo: 3, openHour: 9, closeHour: 11,
            session: SessionType::Opening, regime: MarketRegime::TrendingUp,
            journal: [
                'setup'      => SetupType::Breakout,
                'confidence' => 8,
                'before'     => EmotionState::Confident,
                'after'      => EmotionState::Calm,
                'notes'      => 'Clean break of 30m range with volume confirmation.',
                'mistakes'   => null,
                'lessons'    => 'Trust the plan when context aligns.',
            ],
        );

        // 2. Closed winner — long GOLD via ORB, in morning batch
        $this->closedExecution(
            user: $user, version: $orbV1, group: $morningBatch,
            symbol: 'GOLDM', direction: Direction::Long,
            qty: '50', plannedEntry: '74200.00', stop: '74050.00', target: '74500.00',
            entryFill: '74210.00', exitFill: '74480.00',
            daysAgo: 3, openHour: 9, closeHour: 12,
            session: SessionType::Opening, regime: MarketRegime::TrendingUp,
            journal: [
                'setup'      => SetupType::Breakout,
                'confidence' => 7,
                'before'     => EmotionState::Calm,
                'after'      => EmotionState::Confident,
                'notes'      => 'Slight slippage on entry, exited near target.',
                'mistakes'   => null,
                'lessons'    => null,
            ],
        );

        // 3. Closed loser — long NATURALGAS via ORB, in morning batch (stopped out)
        $this->closedExecution(
            user: $user, version: $orbV1, group: $morningBatch,
            symbol: 'NATURALGAS', direction: Direction::Long,
            qty: '1250', plannedEntry: '252.00', stop: '249.00', target: '258.00',
            entryFill: '252.20', exitFill: '249.10',
            daysAgo: 3, openHour: 9, closeHour: 10,
            session: SessionType::Opening, regime: MarketRegime::Volatile,
            journal: [
                'setup'      => SetupType::Breakout,
                'confidence' => 6,
                'before'     => EmotionState::Uncertain,
                'after'      => EmotionState::Frustrated,
                'notes'      => 'Stopped on the dollar. Range was tight.',
                'mistakes'   => 'Sized too aggressively for a tight stop.',
                'lessons'    => 'Halve size when stop is < 1.5x ATR.',
            ],
        );

        // 4. Closed winner — short COPPER via VWAP reversion
        $this->closedExecution(
            user: $user, version: $vwapV1, group: null,
            symbol: 'COPPER', direction: Direction::Short,
            qty: '500', plannedEntry: '825.00', stop: '829.00', target: '816.00',
            entryFill: '824.80', exitFill: '817.20',
            daysAgo: 5, openHour: 13, closeHour: 14,
            session: SessionType::MidDay, regime: MarketRegime::Ranging,
            journal: [
                'setup'      => SetupType::Reversal,
                'confidence' => 7,
                'before'     => EmotionState::Calm,
                'after'      => EmotionState::Confident,
                'notes'      => 'Textbook 2-ATR extension, faded back to VWAP.',
                'mistakes'   => null,
                'lessons'    => null,
            ],
        );

        // 5. Closed loser — long SILVERM via VWAP (didn't revert)
        $this->closedExecution(
            user: $user, version: $vwapV1, group: null,
            symbol: 'SILVERM', direction: Direction::Long,
            qty: '60', plannedEntry: '92800.00', stop: '92500.00', target: '93350.00',
            entryFill: '92810.00', exitFill: '92520.00',
            daysAgo: 7, openHour: 14, closeHour: 15,
            session: SessionType::MidDay, regime: MarketRegime::TrendingDown,
            journal: [
                'setup'      => SetupType::Reversal,
                'confidence' => 5,
                'before'     => EmotionState::Anxious,
                'after'      => EmotionState::Frustrated,
                'notes'      => 'Counter-trend entry against momentum.',
                'mistakes'   => 'Took reversion in trending regime.',
                'lessons'    => 'Skip VWAP reversion when daily regime is trending strongly.',
            ],
        );

        // 6. Open — long CRUDEOIL via ORB
        $openedAt = Carbon::now()->subHours(2);
        $exec = StrategyExecution::create([
            'user_id'              => $user->id,
            'strategy_version_id'  => $orbV1->id,
            'execution_group_id'   => null,
            'symbol'               => 'CRUDEOIL',
            'market'               => Market::MCX->value,
            'direction'            => Direction::Long->value,
            'session_type'         => SessionType::Opening->value,
            'market_regime'        => MarketRegime::TrendingUp->value,
            'execution_environment'=> ExecutionEnvironment::Live->value,
            'planned_quantity'     => '100',
            'planned_entry'        => '6905.00',
            'planned_stop'         => '6880.00',
            'planned_target'       => '6960.00',
            'status'               => ExecutionStatus::Open->value,
            'planned_at'           => $openedAt->copy()->subMinutes(10),
            'opened_at'            => $openedAt,
        ]);
        TradeLeg::create([
            'strategy_execution_id' => $exec->id,
            'kind'                  => LegKind::Entry->value,
            'side'                  => LegSide::Buy->value,
            'quantity'              => '100',
            'price'                 => '6907.00',
            'fees'                  => '40.00',
            'executed_at'           => $openedAt,
        ]);

        // 7. Planned — long GOLDM, awaiting trigger
        StrategyExecution::create([
            'user_id'              => $user->id,
            'strategy_version_id'  => $orbV1->id,
            'execution_group_id'   => null,
            'symbol'               => 'GOLDM',
            'market'               => Market::MCX->value,
            'direction'            => Direction::Long->value,
            'session_type'         => SessionType::Opening->value,
            'market_regime'        => null,
            'execution_environment'=> ExecutionEnvironment::Live->value,
            'planned_quantity'     => '50',
            'planned_entry'        => '74600.00',
            'planned_stop'         => '74450.00',
            'planned_target'       => '74900.00',
            'status'               => ExecutionStatus::Planned->value,
            'planned_at'           => Carbon::now()->subMinutes(30),
        ]);

        // 8. Cancelled — short SILVERM, plan invalidated before fill
        StrategyExecution::create([
            'user_id'              => $user->id,
            'strategy_version_id'  => $vwapV1->id,
            'execution_group_id'   => null,
            'symbol'               => 'SILVERM',
            'market'               => Market::MCX->value,
            'direction'            => Direction::Short->value,
            'session_type'         => SessionType::MidDay->value,
            'market_regime'        => MarketRegime::Quiet->value,
            'execution_environment'=> ExecutionEnvironment::Live->value,
            'planned_quantity'     => '60',
            'planned_entry'        => '93100.00',
            'planned_stop'         => '93350.00',
            'planned_target'       => '92650.00',
            'status'               => ExecutionStatus::Cancelled->value,
            'planned_at'           => Carbon::now()->subDays(1)->setTime(13, 0),
        ]);
    }

    /**
     * Build a closed execution with entry + exit legs and (optionally) a journal entry.
     */
    private function closedExecution(
        User $user,
        StrategyVersion $version,
        ?ExecutionGroup $group,
        string $symbol,
        Direction $direction,
        string $qty,
        string $plannedEntry,
        string $stop,
        string $target,
        string $entryFill,
        string $exitFill,
        int $daysAgo,
        int $openHour,
        int $closeHour,
        SessionType $session,
        MarketRegime $regime,
        ?array $journal,
    ): void {
        $openedAt = Carbon::now()->subDays($daysAgo)->setTime($openHour, 30);
        $closedAt = Carbon::now()->subDays($daysAgo)->setTime($closeHour, 0);

        $entrySide = $direction === Direction::Long ? LegSide::Buy : LegSide::Sell;
        $exitSide  = $direction === Direction::Long ? LegSide::Sell : LegSide::Buy;

        $entry = (object) [
            'side' => $entrySide, 'price' => $entryFill, 'quantity' => $qty, 'fees' => '40.00',
        ];
        $exit = (object) [
            'side' => $exitSide, 'price' => $exitFill, 'quantity' => $qty, 'fees' => '40.00',
        ];

        $realizedPnl = PnlCalculator::realizedFromLegs([$entry, $exit]);
        $rMultiple   = PnlCalculator::rMultiple($qty, $plannedEntry, $stop, $realizedPnl);

        $exec = StrategyExecution::create([
            'user_id'              => $user->id,
            'strategy_version_id'  => $version->id,
            'execution_group_id'   => $group?->id,
            'symbol'               => $symbol,
            'market'               => Market::MCX->value,
            'direction'            => $direction->value,
            'session_type'         => $session->value,
            'market_regime'        => $regime->value,
            'execution_environment'=> ExecutionEnvironment::Live->value,
            'planned_quantity'     => $qty,
            'planned_entry'        => $plannedEntry,
            'planned_stop'         => $stop,
            'planned_target'       => $target,
            'realized_pnl'         => $realizedPnl,
            'realized_r'           => $rMultiple,
            'status'               => ExecutionStatus::Closed->value,
            'planned_at'           => $openedAt->copy()->subMinutes(15),
            'opened_at'            => $openedAt,
            'closed_at'            => $closedAt,
        ]);

        TradeLeg::create([
            'strategy_execution_id' => $exec->id,
            'kind'                  => LegKind::Entry->value,
            'side'                  => $entrySide->value,
            'quantity'              => $qty,
            'price'                 => $entryFill,
            'fees'                  => '40.00',
            'executed_at'           => $openedAt,
        ]);

        TradeLeg::create([
            'strategy_execution_id' => $exec->id,
            'kind'                  => LegKind::Exit->value,
            'side'                  => $exitSide->value,
            'quantity'              => $qty,
            'price'                 => $exitFill,
            'fees'                  => '40.00',
            'executed_at'           => $closedAt,
        ]);

        if ($journal !== null) {
            JournalEntry::create([
                'strategy_execution_id' => $exec->id,
                'execution_group_id'    => $group?->id,
                'setup_type'            => $journal['setup']->value,
                'confidence_rating'     => $journal['confidence'],
                'emotion_before'        => $journal['before']->value,
                'emotion_after'         => $journal['after']->value,
                'execution_notes'       => $journal['notes'],
                'mistakes'              => $journal['mistakes'],
                'lessons'               => $journal['lessons'],
            ]);
        }
    }
}
