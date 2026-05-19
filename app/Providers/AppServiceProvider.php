<?php

namespace App\Providers;

use App\Domain\Evidence\Models\ExecutionEvidence;
use App\Domain\Execution\Models\ExecutionGroup;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Trades\Models\Trade;
use App\Policies\EvidencePolicy;
use App\Policies\ExecutionGroupPolicy;
use App\Policies\ExecutionPolicy;
use App\Policies\StrategyPolicy;
use App\Policies\TradePolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        Gate::policy(Trade::class,             TradePolicy::class);
        Gate::policy(Strategy::class,          StrategyPolicy::class);
        Gate::policy(StrategyExecution::class, ExecutionPolicy::class);
        Gate::policy(ExecutionGroup::class,    ExecutionGroupPolicy::class);
        Gate::policy(ExecutionEvidence::class, EvidencePolicy::class);
    }
}
