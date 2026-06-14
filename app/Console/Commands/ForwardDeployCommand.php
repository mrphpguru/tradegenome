<?php

namespace App\Console\Commands;

use App\Domain\Validation\DTOs\CostModel;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Domain\Validation\Services\ForwardTestDeployer;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * FT-1 — deploy a strategy as a forward test. Freezes the ruleset + cost model, captures the
 * in-sample backtest baseline, and starts tracking from `--as-of` (default: now).
 */
class ForwardDeployCommand extends Command
{
    protected $signature = 'forward:deploy
        {strategy : Strategy definition name or id}
        {--user= : User email or id (default: first user)}
        {--capital=100000 : Starting capital}
        {--as-of= : Deployment date Y-m-d (default: today)}
        {--brokerage=20} {--exchange-bps=0.5} {--stt-bps=1.25} {--slippage-bps=1.0}';

    protected $description = 'Deploy a strategy as a forward test (FT-1).';

    public function handle(ForwardTestDeployer $deployer): int
    {
        $strategy = StrategyDefinition::query()
            ->where('name', $this->argument('strategy'))
            ->orWhere('id', is_numeric($this->argument('strategy')) ? (int) $this->argument('strategy') : 0)
            ->first();
        if ($strategy === null) {
            $this->error("Strategy [{$this->argument('strategy')}] not found.");

            return self::FAILURE;
        }

        $user = $this->resolveUser();
        if ($user === null) {
            $this->error('No user found to own the forward test.');

            return self::FAILURE;
        }

        $deployedAt = $this->option('as-of') ? CarbonImmutable::parse($this->option('as-of'))->startOfDay() : CarbonImmutable::now();
        $costs = new CostModel(
            (float) $this->option('brokerage'), (float) $this->option('exchange-bps'),
            (float) $this->option('stt-bps'), (float) $this->option('slippage-bps'),
        );

        $test = $deployer->deploy($strategy, $user, (float) $this->option('capital'), $costs, $deployedAt);

        $this->info("Deployed forward test #{$test->id}: {$strategy->name} ({$test->instrument} {$test->granularity}) as of {$deployedAt->toDateString()}.");
        if (($test->baseline['available'] ?? false) === true) {
            $b = $test->baseline;
            $this->line("Baseline (in-sample): win rate {$b['winRatePct']}% · net {$b['netReturnPct']}% · {$b['tradeCount']} trades.");
        } else {
            $this->warn('No pre-deployment data — baseline unavailable. Forward tracking will still run as candles arrive.');
        }
        $this->line('Run `php artisan forward:advance --all` to capture today\'s snapshot.');

        return self::SUCCESS;
    }

    private function resolveUser(): ?User
    {
        $opt = $this->option('user');
        if ($opt === null) {
            return User::query()->orderBy('id')->first();
        }

        return User::query()->where('email', $opt)->orWhere('id', is_numeric($opt) ? (int) $opt : 0)->first();
    }
}
