<?php

namespace Tests\Feature\Admin;

use App\Domain\PublicLab\Services\BuilderJobs;
use App\Domain\Strategy\Enums\TestRunStatus;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyTestRun;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Livewire\Admin\BuilderTradeStory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Owner 24 Dec 2026: a tested trade's Story is made by Sentinel's builder job (never a chart viewer) and says so meanwhile. */
class BuilderTradeStoryTest extends TestCase
{
    use RefreshDatabase;

    private function version(User $u): StrategyVersion
    {
        $s = Strategy::create(['user_id' => $u->id, 'name' => 'MACD flip']);

        return StrategyVersion::create(['strategy_id' => $s->id, 'version_number' => 1, 'is_active' => true, 'effective_from' => now(),
            'ir' => ['name' => 'MACD flip', 'key' => 'k']]);
    }

    public function test_it_asks_the_builder_job_says_it_is_making_the_story_then_draws_it(): void
    {
        $u = User::factory()->create(['is_super_admin' => true]);
        $v = $this->version($u);
        $jobs = new class extends BuilderJobs
        {
            public array $asked = [];

            public bool $done = false;

            public function story(int $version, int $confMs, ?string $market, int $user, array $words = []): ?array
            {
                $this->asked[] = [$version, $confMs, $market];

                return ['job' => 'j1'];
            }

            public function result(string $id): ?array
            {
                return $this->done ? ['ok' => true, 'story' => ['steps' => []], 'bars' => [[1, 1, 1, 1, 1]], 'tf_ms' => 900000] : null;
            }
        };
        $this->app->instance(BuilderJobs::class, $jobs);
        $c = Livewire::actingAs($u)->test(BuilderTradeStory::class, ['version' => $v->id, 'conf' => 1770885000000])
            ->set('market', 'xau')->call('tick')
            ->assertSee('MACD flip')->assertSee("Making this trade's story from our candles", false);
        $this->assertSame([[$v->id, 1770885000000, 'xau']], $jobs->asked);
        $jobs->done = true;
        $c->call('tick')->assertSet('state', 'shown')->assertDispatched('builder-preview')->assertSee('The trade as the rule saw it');
    }

    public function test_a_story_made_before_opens_at_once_and_a_failure_is_said_in_words(): void
    {
        $u = User::factory()->create(['is_super_admin' => true]);
        $v = $this->version($u);
        $this->app->instance(BuilderJobs::class, new class extends BuilderJobs
        {
            public function story(int $version, int $confMs, ?string $market, int $user, array $words = []): ?array
            {
                return $confMs === 1 ? ['story' => ['ok' => true, 'story' => ['steps' => []], 'bars' => [], 'tf_ms' => 1]] : null;
            }
        });
        Livewire::actingAs($u)->test(BuilderTradeStory::class, ['version' => $v->id, 'conf' => 1])->call('tick')->assertSet('state', 'shown');
        Livewire::actingAs($u)->test(BuilderTradeStory::class, ['version' => $v->id, 'conf' => 2])->call('tick')
            ->assertSet('state', 'failed')->assertSee('Sentinel can')->assertSee('reach', false);
    }

    public function test_an_mcx_story_names_its_contract_and_its_place_among_the_tests_trades(): void
    {
        $u = User::factory()->create(['is_super_admin' => true]);
        $v = $this->version($u);
        $t = fn (int $i) => ['entry_ms' => 1770886800000 + $i * 86400000, 'conf_ms' => 1770885000000 + $i * 86400000, 'side' => 'sell', 'net_inr' => -412.0];
        $run = StrategyTestRun::create(['strategy_version_id' => $v->id, 'market' => 'mcx_crude', 'period' => 'all', 'kind' => 'official',
            'status' => TestRunStatus::Done, 'result' => ['trade_list' => [$t(0), $t(1), $t(2)]], 'requested_by' => $u->id]);
        $this->app->instance(BuilderJobs::class, new class extends BuilderJobs
        {
            public function story(int $version, int $confMs, ?string $market, int $user, array $words = []): ?array
            {
                return ['story' => ['ok' => true, 'story' => ['steps' => []], 'bars' => [], 'tf_ms' => 900000, 'contract' => 'CRUDEOIL Oct future']];
            }
        });
        Livewire::actingAs($u)->withQueryParams(['market' => 'mcx_crude', 'run' => $run->id])
            ->test(BuilderTradeStory::class, ['version' => $v->id, 'conf' => 1770885000000 + 86400000])->call('tick')
            ->assertSee('Trade 2 of 3 · Backtest')->assertSee('aria-label="Trade 1"', false)->assertSee('aria-label="Trade 3"', false)->assertSee('MACD flip')->assertSee('/admin/system/strategy-builder', false)->assertDontSee('href="'.url()->previous().'"', false)
            ->assertSee('The day on the chart: CRUDEOIL Oct future.')
            ->assertSee('/system/strategy-builder/story/'.$v->id.'/'.(1770885000000 + 2 * 86400000).'?market=mcx_crude&amp;run='.$run->id, false);
    }
}
