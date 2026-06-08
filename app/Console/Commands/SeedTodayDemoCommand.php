<?php

namespace App\Console\Commands;

use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Enums\LegKind;
use App\Domain\Execution\Enums\LegSide;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Execution\Models\TradeLeg;
use App\Domain\Journal\Models\JournalEntry;
use App\Domain\Preparation\Models\DailyPreparation;
use App\Domain\Preparation\Models\ExecutionChecklist;
use App\Domain\Preparation\Models\TradePlan;
use App\Domain\Preparation\Models\TradePlanScenario;
use App\Domain\Review\Models\ExecutionReview;
use App\Domain\Review\Models\ExecutionReviewVersion;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Dev convenience: provision a fully-dressed "today" for one user so the
 * /admin/today cockpit + daily scorecard light up end-to-end (prep → plan →
 * scenario → plan-linked closed trade → review → journal). Idempotent: it
 * upserts the prep and only adds the plan/trade once per day.
 */
class SeedTodayDemoCommand extends Command
{
    protected $signature = 'today:seed-demo {email : The user to provision today for}';

    protected $description = 'Provision a populated "today" (prep, plan, plan-linked reviewed trade) for a user.';

    public function handle(): int
    {
        $user = User::where('email', $this->argument('email'))->first();
        if ($user === null) {
            $this->error("No user with email {$this->argument('email')}.");

            return self::FAILURE;
        }

        $tz = $user->timezone ?? config('app.timezone', 'UTC');
        $today = CarbonImmutable::now($tz);
        $dateStr = $today->format('Y-m-d');

        DB::transaction(function () use ($user, $tz, $today, $dateStr) {
            $version = $this->strategyVersion($user);

            $prep = DailyPreparation::updateOrCreate(
                ['user_id' => $user->id, 'prep_date' => $dateStr],
                [
                    'market_bias' => 'bullish',
                    'bias_confidence' => 60,
                    'watchlist' => ['NIFTY', 'BANKNIFTY', 'CRUDEOIL'],
                    'news_summary' => 'Positive global cues; FII net buyers yesterday.',
                    'notes' => 'Watch the opening range on Bank Nifty.',
                ],
            );

            $plan = TradePlan::firstOrCreate(
                ['daily_preparation_id' => $prep->id, 'user_id' => $user->id, 'symbol' => 'BANKNIFTY'],
                [
                    'market' => Market::NSE->value,
                    'strategy_version_id' => $version->id,
                    'bias' => 'bullish',
                    'conviction' => 60,
                    'support' => '48000',
                    'resistance' => '48600',
                ],
            );

            if ($plan->scenarios()->count() === 0) {
                TradePlanScenario::create([
                    'trade_plan_id' => $plan->id, 'user_id' => $user->id,
                    'type' => 'bullish', 'conditions' => 'Hold above 48,200 with rising OI',
                    'entry' => '48250', 'stop' => '48050', 'target' => '48650', 'sort_order' => 0,
                ]);
            }

            $alreadyTraded = StrategyExecution::query()
                ->where('user_id', $user->id)
                ->where('trade_plan_id', $plan->id)
                ->exists();

            if (! $alreadyTraded) {
                $closed = $today->setTime(11, 30);
                $exec = StrategyExecution::create([
                    'user_id' => $user->id,
                    'strategy_version_id' => $version->id,
                    'trade_plan_id' => $plan->id,
                    'symbol' => 'BANKNIFTY',
                    'market' => Market::NSE->value,
                    'direction' => Direction::Long->value,
                    'status' => ExecutionStatus::Closed->value,
                    'realized_pnl' => '4200',
                    'realized_r' => '1.80',
                    'planned_entry' => '48250',
                    'planned_stop' => '48050',
                    'planned_target' => '48650',
                    'planned_quantity' => '30',
                    'planned_at' => $today->setTime(9, 15)->utc(),
                    'opened_at' => $today->setTime(9, 45)->utc(),
                    'closed_at' => $closed->utc(),
                ]);

                TradeLeg::create([
                    'strategy_execution_id' => $exec->id,
                    'kind' => LegKind::Entry->value,
                    'side' => LegSide::Buy->value,
                    'quantity' => '30',
                    'price' => '48260',
                    'executed_at' => $today->setTime(9, 45)->utc(),
                ]);

                $review = ExecutionReview::create([
                    'user_id' => $user->id,
                    'strategy_execution_id' => $exec->id,
                    'strategy_version_id' => $version->id,
                    'status' => 'submitted',
                    'first_submitted_at' => $closed->utc(),
                    'last_submitted_at' => $closed->utc(),
                ]);
                $reviewVersion = ExecutionReviewVersion::create([
                    'execution_review_id' => $review->id,
                    'version_number' => 1,
                    'followed_plan' => 'yes',
                    'dominant_emotion' => 'calm',
                    'lesson_learned' => 'Waited for the level to confirm before entering.',
                    'submitted_at' => $closed->utc(),
                ]);
                $review->update(['current_version_id' => $reviewVersion->id]);

                JournalEntry::create([
                    'strategy_execution_id' => $exec->id,
                    'execution_notes' => 'Entered on the retest of 48,250 with OI building.',
                ]);
            }

            // A live (open) trade so the cockpit's Live section + pre-trade
            // checklist are visible too.
            $hasOpen = StrategyExecution::query()
                ->where('user_id', $user->id)
                ->where('status', ExecutionStatus::Open->value)
                ->where('trade_plan_id', $plan->id)
                ->exists();

            if (! $hasOpen) {
                $open = StrategyExecution::create([
                    'user_id' => $user->id,
                    'strategy_version_id' => $version->id,
                    'trade_plan_id' => $plan->id,
                    'symbol' => 'NIFTY',
                    'market' => Market::NSE->value,
                    'direction' => Direction::Long->value,
                    'status' => ExecutionStatus::Open->value,
                    'planned_entry' => '24800',
                    'planned_stop' => '24720',
                    'planned_target' => '24980',
                    'planned_quantity' => '50',
                    'planned_at' => $today->setTime(9, 20)->utc(),
                    'opened_at' => $today->setTime(10, 5)->utc(),
                ]);

                TradeLeg::create([
                    'strategy_execution_id' => $open->id,
                    'kind' => LegKind::Entry->value,
                    'side' => LegSide::Buy->value,
                    'quantity' => '50',
                    'price' => '24810',
                    'executed_at' => $today->setTime(10, 5)->utc(),
                ]);

                ExecutionChecklist::create([
                    'strategy_execution_id' => $open->id,
                    'user_id' => $user->id,
                    'bias_confirmed' => true,
                    'trend_confirmed' => true,
                    'risk_calculated' => true,
                ]);
            }
        });

        $this->info("Provisioned today ({$dateStr}) for {$user->email}.");
        $this->line('Open /admin/today (log in as this user) to see the cockpit + scorecard populated.');

        return self::SUCCESS;
    }

    private function strategyVersion(User $user): StrategyVersion
    {
        $version = StrategyVersion::query()
            ->whereHas('strategy', fn ($q) => $q->where('user_id', $user->id))
            ->where('is_active', true)
            ->first();

        if ($version !== null) {
            return $version;
        }

        $strategy = Strategy::firstOrCreate(
            ['user_id' => $user->id, 'name' => 'Opening Range Breakout'],
        );

        return StrategyVersion::create([
            'strategy_id' => $strategy->id,
            'version_number' => 1,
            'is_active' => true,
            'effective_from' => now(),
        ]);
    }
}
