<?php

namespace App\Console\Commands;

use App\Domain\Validation\Enums\ForwardTestStatus;
use App\Domain\Validation\Models\ForwardTest;
use App\Domain\Validation\Services\ForwardTestAdvancer;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * FT-1 — capture today's snapshot for active forward tests (idempotent per day). Read-only;
 * scheduled after the market close. Re-runs the frozen pipeline over the post-deploy window.
 */
class ForwardAdvanceCommand extends Command
{
    protected $signature = 'forward:advance
        {id? : A specific forward test id}
        {--all : Advance every active forward test}
        {--as-of= : As-of date Y-m-d (default: today)}';

    protected $description = 'Advance forward tests by one daily snapshot (FT-1).';

    public function handle(ForwardTestAdvancer $advancer): int
    {
        $asOf = $this->option('as-of') ? CarbonImmutable::parse($this->option('as-of'))->endOfDay() : CarbonImmutable::now();

        $tests = $this->argument('id')
            ? ForwardTest::query()->whereKey($this->argument('id'))->get()
            : ForwardTest::query()->where('status', ForwardTestStatus::Active)->get();

        if ($tests->isEmpty()) {
            $this->warn('No forward tests to advance.');

            return self::SUCCESS;
        }

        foreach ($tests as $test) {
            $snap = $advancer->advance($test, $asOf);
            $this->line("#{$test->id} {$test->instrument} — {$snap->trades_completed} trades · net {$snap->net_return_pct}% · {$snap->bars_evaluated} bars ({$snap->as_of_date->toDateString()}).");
        }

        $this->info("Advanced {$tests->count()} forward test(s).");

        return self::SUCCESS;
    }
}
